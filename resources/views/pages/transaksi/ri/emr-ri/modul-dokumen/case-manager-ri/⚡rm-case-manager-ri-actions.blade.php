<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/case-manager-ri/rm-case-manager-ri-actions.blade.php
// Case Manager (MPP) — DUA list independen: Form A (Skrining Awal) & Form B (Pelaksanaan/Monitoring).
// Pola multi-entri: Draft (nyicil) + Lanjutkan Pengisian + TTD-Kunci (finalize) + Lihat (read-only) + tabel expandable.
// Disimpan ke datadaftarri_json → formMPP.formA[] / formMPP.formB[]. Kunci entri stabil = formA_id / formB_id (uuid).
// FINAL = petugas sudah TTD (tandaTanganPetugas.petugasName terisi). Stempel NAMA saja (tanpa gambar), jabatan MPP.
// Model diterapkan ke KEDUA list secara independen (editingKeyA/B, viewOnlyA/B).

use Livewire\Attributes\On;
use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    public bool $disabled = false;
    /** IRISAN dokumen: cabang `formMPP` + nomor RM pasien. */
    public array $formMPP = [];
    public string $regNoPasien = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan + regNo yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->formMPP = $data['formMPP'] ?? [];
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
    }

    public array $formA = [
        'formA_id' => '',
        'tipeForm' => 'FormA',
        'tanggal' => '',
        'indentifikasiKasus' => '',
        'assessment' => '',
        'perencanaan' => '',
        'tandaTanganPetugas' => ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'],
    ];

    public array $formB = [
        'formB_id' => '',
        'tipeForm' => 'FormB',
        'formA_id' => '',
        'tanggal' => '',
        'pelaksanaanMonitoring' => '',
        'advokasiKolaborasi' => '',
        'terminasi' => '',
        'tandaTanganPetugas' => ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'],
    ];

    // Kunci entri yang sedang diedit per-list (formA_id / formB_id). null = sedang membuat entri baru.
    public ?string $editingKeyA = null;
    public ?string $editingKeyB = null;

    // true = entri terkunci sedang ditampilkan (read-only) di form section tsb.
    public bool $viewOnlyA = false;
    public bool $viewOnlyB = false;

    // Formulir yang sedang dibuka di modal: 'formA' atau 'formB'. Daftar entri keduanya ada di kartu.
    public string $formulirAktif = 'formA';

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-case-manager-ri'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: $this->riHdrNo;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-case-manager-ri']);

        if ($this->riHdrNo) {
            $this->loadData();
        }
    }

    private function loadData(): void
    {
        $data = $this->findDataRI($this->riHdrNo);
        if (!$data) {
            return;
        }
        $this->muatDariDokumen($data);
        $this->formMPP ??= ['formA' => [], 'formB' => []];
        $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled;
    }

    /* ===============================
     | OPEN / CLOSE MODAL — pola standar modul-dokumen (kartu + tombol Buka → x-modal)
     =============================== */
    /** Tombol kartu "Isi Form A Baru". Form B dibuka dari baris Form A induknya (tambahFormB). */
    public function openModal(): void
    {
        if (!$this->bolehTambahEntri()) {
            return;
        }

        $this->cancelEditA();
        $this->formA['tanggal'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->bukaFormulir('formA');
    }

    public function tambahFormB(string $formA_id): void
    {
        if (!$this->bolehTambahEntri()) {
            return;
        }

        $this->cancelEditB();
        $this->formB['formA_id'] = $formA_id;
        $this->formB['tanggal'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->bukaFormulir('formB');
    }

    private function bolehTambahEntri(): bool
    {
        if (!$this->riHdrNo || $this->disabled || !$this->bacaUlangDokumen()) {
            return false;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return false;
        }

        return true;
    }

    /** Baca ulang dokumen dari database — kartu bisa sudah lama terbuka saat tombolnya diklik. */
    private function bacaUlangDokumen(): bool
    {
        $data = $this->findDataRI($this->riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled;

        return true;
    }

    private function bukaFormulir(string $formulir): void
    {
        $this->formulirAktif = $formulir;
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: "rm-case-manager-ri-{$this->riHdrNo}");
    }

    public function closeModal(): void
    {
        $this->cancelEditA();
        $this->cancelEditB();
        $this->dispatch('case-manager-ri-bersih');
        $this->dispatch('close-modal', name: "rm-case-manager-ri-{$this->riHdrNo}");
    }

    /** "Simpan" di peringatan belum-disimpan modal → draft formulir yang sedang terbuka. */
    #[On('simpan-case-manager-ri')]
    public function simpanFormulirAktif(): void
    {
        $this->formulirAktif === 'formB' ? $this->saveDraftB() : $this->saveDraftA();
    }

    /* ===============================
     | SET TANGGAL SEKARANG
     =============================== */
    public function setTanggalFormA(): void
    {
        if ($this->isFormLocked || $this->viewOnlyA) {
            return;
        }
        $this->formA['tanggal'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    public function setTanggalFormB(): void
    {
        if ($this->isFormLocked || $this->viewOnlyB) {
            return;
        }
        $this->formB['tanggal'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | HELPER — status entri (FINAL = petugas sudah TTD)
     =============================== */
    public function entryIsFinal(array $e): bool
    {
        return array_key_exists('finalized', $e)
            ? (bool) $e['finalized']
            : !empty(data_get($e, 'tandaTanganPetugas.petugasName'));
    }

    /* ===============================
     | BUILD ENTRY (dari state form) — id = key, + flag finalized
     =============================== */
    private function buildEntryA(string $key, bool $finalized): array
    {
        return [
            'formA_id' => $key,
            'tipeForm' => 'FormA',
            'tanggal' => $this->formA['tanggal'] ?? '',
            'indentifikasiKasus' => $this->formA['indentifikasiKasus'] ?? '',
            'assessment' => $this->formA['assessment'] ?? '',
            'perencanaan' => $this->formA['perencanaan'] ?? '',
            'tandaTanganPetugas' => [
                'petugasCode' => $this->formA['tandaTanganPetugas']['petugasCode'] ?? '',
                'petugasName' => $this->formA['tandaTanganPetugas']['petugasName'] ?? '',
                'jabatan' => $this->formA['tandaTanganPetugas']['jabatan'] ?? 'MPP',
            ],
            'finalized' => $finalized,
        ];
    }

    private function buildEntryB(string $key, bool $finalized): array
    {
        return [
            'formB_id' => $key,
            'tipeForm' => 'FormB',
            'formA_id' => $this->formB['formA_id'] ?? '',
            'tanggal' => $this->formB['tanggal'] ?? '',
            'pelaksanaanMonitoring' => $this->formB['pelaksanaanMonitoring'] ?? '',
            'advokasiKolaborasi' => $this->formB['advokasiKolaborasi'] ?? '',
            'terminasi' => $this->formB['terminasi'] ?? '',
            'tandaTanganPetugas' => [
                'petugasCode' => $this->formB['tandaTanganPetugas']['petugasCode'] ?? '',
                'petugasName' => $this->formB['tandaTanganPetugas']['petugasName'] ?? '',
                'jabatan' => $this->formB['tandaTanganPetugas']['jabatan'] ?? 'MPP',
            ],
            'finalized' => $finalized,
        ];
    }

    /* ===============================
     | PERSIST (add / update by formA_id | formB_id) — tolak update entri final
     =============================== */
    private function persistEntryA(string $key, bool $finalized, string $logVerb): void
    {
        $entry = $this->buildEntryA($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb) {
            $this->lockRIRow($this->riHdrNo);

            $fresh = $this->findDataRI($this->riHdrNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
            }
            $fresh['formMPP'] ??= ['formA' => [], 'formB' => []];
            $fresh['formMPP']['formA'] ??= [];

            $list = $fresh['formMPP']['formA'];
            $idx = collect($list)->search(fn($it) => ($it['formA_id'] ?? '') === $key);
            if ($idx === false) {
                $entry['created_at'] = now()->format('Y-m-d H:i:s');
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $entry['created_at'] = $list[$idx]['created_at'] ?? now()->format('Y-m-d H:i:s');
                $entry['updated_at'] = now()->format('Y-m-d H:i:s');
                $list[$idx] = $entry;
            }
            $fresh['formMPP']['formA'] = array_values($list);

            $this->updateJsonRI((int) $this->riHdrNo, $fresh);
            $this->formMPP = $fresh['formMPP'] ?? [];

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Form A (Skrining MPP) — ' . ($entry['tanggal'] ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    private function persistEntryB(string $key, bool $finalized, string $logVerb): void
    {
        $entry = $this->buildEntryB($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb) {
            $this->lockRIRow($this->riHdrNo);

            $fresh = $this->findDataRI($this->riHdrNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
            }
            $fresh['formMPP'] ??= ['formA' => [], 'formB' => []];
            $fresh['formMPP']['formB'] ??= [];

            $list = $fresh['formMPP']['formB'];
            $idx = collect($list)->search(fn($it) => ($it['formB_id'] ?? '') === $key);
            if ($idx === false) {
                $entry['created_at'] = now()->format('Y-m-d H:i:s');
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $entry['created_at'] = $list[$idx]['created_at'] ?? now()->format('Y-m-d H:i:s');
                $entry['updated_at'] = now()->format('Y-m-d H:i:s');
                $list[$idx] = $entry;
            }
            $fresh['formMPP']['formB'] = array_values($list);

            $this->updateJsonRI((int) $this->riHdrNo, $fresh);
            $this->formMPP = $fresh['formMPP'] ?? [];

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Form B (Pelaksanaan MPP) — ' . ($entry['tanggal'] ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa TTD & tanpa validasi penuh)
     =============================== */
    public function saveDraftA(): void
    {
        if ($this->isFormLocked || $this->viewOnlyA) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if (blank($this->formA['indentifikasiKasus'] ?? null)) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal Identifikasi Kasus untuk menyimpan draft Form A.');
            return;
        }

        // Draft = belum ditandatangani; stempel hanya diberikan kunciFormA() saat kunci.
        $this->formA['tandaTanganPetugas'] = ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];

        $key = $this->editingKeyA ?: (string) Str::uuid();

        try {
            $this->persistEntryA($key, false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft Form A tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    public function saveDraftB(): void
    {
        if ($this->isFormLocked || $this->viewOnlyB) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if (blank($this->formB['formA_id'] ?? null)) {
            $this->dispatch('toast', type: 'error', message: 'Pilih referensi Form A terlebih dahulu.');
            return;
        }
        if (blank($this->formB['pelaksanaanMonitoring'] ?? null)) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal Pelaksanaan & Monitoring untuk menyimpan draft Form B.');
            return;
        }

        // Draft = belum ditandatangani; stempel hanya diberikan kunciFormB() saat kunci.
        $this->formB['tandaTanganPetugas'] = ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];

        $key = $this->editingKeyB ?: (string) Str::uuid();

        try {
            $this->persistEntryB($key, false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft Form B tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    protected function rules(): array
    {
        return [
            'formA.tanggal' => 'required|date_format:d/m/Y H:i:s',
            'formA.indentifikasiKasus' => 'required|string',
            'formA.assessment' => 'required|string',
            'formA.perencanaan' => 'required|string',
            'formA.tandaTanganPetugas.petugasCode' => 'required|string|max:50',
            'formA.tandaTanganPetugas.petugasName' => 'required|string|max:150',
        ];
    }

    protected function messages(): array
    {
        return [
            'formA.tanggal.required' => ':attribute wajib diisi.',
            'formA.tanggal.date_format' => 'Format :attribute harus dd/mm/yyyy hh:mm:ss.',
            'formA.indentifikasiKasus.required' => ':attribute wajib diisi.',
            'formA.assessment.required' => ':attribute wajib diisi.',
            'formA.perencanaan.required' => ':attribute wajib diisi.',
            'formA.tandaTanganPetugas.petugasCode.required' => ':attribute wajib diisi.',
            'formA.tandaTanganPetugas.petugasCode.max' => ':attribute maksimal :max karakter.',
            'formA.tandaTanganPetugas.petugasName.required' => ':attribute wajib diisi.',
            'formA.tandaTanganPetugas.petugasName.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formA.tanggal' => 'Tanggal',
            'formA.tandaTanganPetugas.petugasCode' => 'Kode petugas',
            'formA.tandaTanganPetugas.petugasName' => 'Nama petugas',
            'formA.indentifikasiKasus' => 'Identifikasi Kasus',
            'formA.assessment' => 'Assessment',
            'formA.perencanaan' => 'Perencanaan',
        ];
    }

    /* ===============================
     | FINALIZE (TTD Petugas & Kunci)
     =============================== */
    public function kunciFormA(): void
    {
        if ($this->isFormLocked || $this->viewOnlyA) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        // Stempel TTD petugas = user login (nama, tanpa gambar), jabatan MPP.
        // Stempel dipasang SEBELUM validasi (rules mewajibkan petugasCode/Name); bila validasi
        // gagal, stempel WAJIB dikembalikan — kalau tidak tombol TTD hilang & draft tampak ber-TTD.
        $stempelSebelumnya = $this->formA['tandaTanganPetugas'] ?? ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];
        $this->formA['tandaTanganPetugas'] = [
            'petugasCode' => auth()->user()->myuser_code ?? '',
            'petugasName' => auth()->user()->myuser_name ?? '',
            'jabatan' => 'MPP',
        ];

        try {
            $this->validateWithToast();
        } catch (ValidationException $exception) {
            $this->formA['tandaTanganPetugas'] = $stempelSebelumnya;
            throw $exception;
        }

        $key = $this->editingKeyA ?: (string) Str::uuid();

        try {
            $this->persistEntryA($key, true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Form A ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    public function kunciFormB(): void
    {
        if ($this->isFormLocked || $this->viewOnlyB) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        // Stempel dipasang SEBELUM validasi (rules mewajibkan petugasCode/Name); bila validasi
        // gagal, stempel WAJIB dikembalikan — kalau tidak tombol TTD hilang & draft tampak ber-TTD.
        $stempelSebelumnya = $this->formB['tandaTanganPetugas'] ?? ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];
        $this->formB['tandaTanganPetugas'] = [
            'petugasCode' => auth()->user()->myuser_code ?? '',
            'petugasName' => auth()->user()->myuser_name ?? '',
            'jabatan' => 'MPP',
        ];

        try {
            $this->validateWithToast(
                [
                    'formB.formA_id' => 'required|string',
                    'formB.tanggal' => 'required|date_format:d/m/Y H:i:s',
                    'formB.pelaksanaanMonitoring' => 'required|string',
                    'formB.advokasiKolaborasi' => 'required|string',
                    'formB.terminasi' => 'required|string',
                    'formB.tandaTanganPetugas.petugasCode' => 'required|string|max:50',
                    'formB.tandaTanganPetugas.petugasName' => 'required|string|max:150',
                ],
                [
                    'formB.formA_id.required' => ':attribute wajib dipilih.',
                    'formB.tanggal.required' => ':attribute wajib diisi.',
                    'formB.tanggal.date_format' => 'Format :attribute harus dd/mm/yyyy hh:mm:ss.',
                    'formB.pelaksanaanMonitoring.required' => ':attribute wajib diisi.',
                    'formB.advokasiKolaborasi.required' => ':attribute wajib diisi.',
                    'formB.terminasi.required' => ':attribute wajib diisi.',
                    'formB.tandaTanganPetugas.petugasCode.required' => ':attribute wajib diisi.',
                    'formB.tandaTanganPetugas.petugasCode.max' => ':attribute maksimal :max karakter.',
                    'formB.tandaTanganPetugas.petugasName.required' => ':attribute wajib diisi.',
                    'formB.tandaTanganPetugas.petugasName.max' => ':attribute maksimal :max karakter.',
                ],
                [
                    'formB.tanggal' => 'Tanggal',
                    'formB.tandaTanganPetugas.petugasCode' => 'Kode petugas',
                    'formB.tandaTanganPetugas.petugasName' => 'Nama petugas',
                    'formB.formA_id' => 'Referensi Form A',
                    'formB.pelaksanaanMonitoring' => 'Pelaksanaan & Monitoring',
                    'formB.advokasiKolaborasi' => 'Advokasi / Kolaborasi',
                    'formB.terminasi' => 'Terminasi',
                ],
            );
        } catch (ValidationException $exception) {
            $this->formB['tandaTanganPetugas'] = $stempelSebelumnya;
            throw $exception;
        }

        $key = $this->editingKeyB ?: (string) Str::uuid();

        try {
            $this->persistEntryB($key, true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Form B ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    /** Batalkan TTD pada form (state form saja, sebelum finalize tersimpan). */
    public function hapusTtdA(): void
    {
        if ($this->isFormLocked || $this->viewOnlyA) {
            return;
        }
        $this->formA['tandaTanganPetugas'] = ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];
    }

    public function hapusTtdB(): void
    {
        if ($this->isFormLocked || $this->viewOnlyB) {
            return;
        }
        $this->formB['tandaTanganPetugas'] = ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];
    }

    /* ===============================
     | EDIT / LIHAT entri
     =============================== */
    private function hydrateFormAFromEntry(array $entry, string $key): void
    {
        $this->formA = [
            'formA_id' => $key,
            'tipeForm' => 'FormA',
            'tanggal' => $entry['tanggal'] ?? '',
            'indentifikasiKasus' => $entry['indentifikasiKasus'] ?? '',
            'assessment' => $entry['assessment'] ?? '',
            'perencanaan' => $entry['perencanaan'] ?? '',
            'tandaTanganPetugas' => [
                'petugasCode' => data_get($entry, 'tandaTanganPetugas.petugasCode', ''),
                'petugasName' => data_get($entry, 'tandaTanganPetugas.petugasName', ''),
                'jabatan' => data_get($entry, 'tandaTanganPetugas.jabatan', 'MPP'),
            ],
        ];
        if (!$this->entryIsFinal($entry)) {
            // Draft tidak boleh membawa stempel (data lama dari bug stempel-sebelum-validasi).
            $this->formA['tandaTanganPetugas'] = ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];
        }
        $this->editingKeyA = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-case-manager-ri');
    }

    private function hydrateFormBFromEntry(array $entry, string $key): void
    {
        $this->formB = [
            'formB_id' => $key,
            'tipeForm' => 'FormB',
            'formA_id' => $entry['formA_id'] ?? '',
            'tanggal' => $entry['tanggal'] ?? '',
            'pelaksanaanMonitoring' => $entry['pelaksanaanMonitoring'] ?? '',
            'advokasiKolaborasi' => $entry['advokasiKolaborasi'] ?? '',
            'terminasi' => $entry['terminasi'] ?? '',
            'tandaTanganPetugas' => [
                'petugasCode' => data_get($entry, 'tandaTanganPetugas.petugasCode', ''),
                'petugasName' => data_get($entry, 'tandaTanganPetugas.petugasName', ''),
                'jabatan' => data_get($entry, 'tandaTanganPetugas.jabatan', 'MPP'),
            ],
        ];
        if (!$this->entryIsFinal($entry)) {
            // Draft tidak boleh membawa stempel (data lama dari bug stempel-sebelum-validasi).
            $this->formB['tandaTanganPetugas'] = ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'];
        }
        $this->editingKeyB = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-case-manager-ri');
    }

    public function editEntryA(string $id): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->formMPP['formA'] ?? [])->firstWhere('formA_id', $id);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri Form A tidak ditemukan.');
            return;
        }
        if ($this->entryIsFinal($entry)) {
            $this->dispatch('toast', type: 'warning', message: 'Entri sudah terkunci, tidak dapat diedit.');
            return;
        }
        $this->viewOnlyA = false;
        $this->hydrateFormAFromEntry($entry, $id);
        $this->dispatch('toast', type: 'info', message: 'Draft Form A dimuat untuk dilanjutkan.');
        $this->bukaFormulir('formA');
    }

    public function viewEntryA(string $id): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->formMPP['formA'] ?? [])->firstWhere('formA_id', $id);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri Form A tidak ditemukan.');
            return;
        }
        $this->viewOnlyA = true;
        $this->hydrateFormAFromEntry($entry, $id);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri Form A terkunci (hanya lihat).');
        $this->bukaFormulir('formA');
    }

    public function editEntryB(string $id): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->formMPP['formB'] ?? [])->firstWhere('formB_id', $id);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri Form B tidak ditemukan.');
            return;
        }
        if ($this->entryIsFinal($entry)) {
            $this->dispatch('toast', type: 'warning', message: 'Entri sudah terkunci, tidak dapat diedit.');
            return;
        }
        $this->viewOnlyB = false;
        $this->hydrateFormBFromEntry($entry, $id);
        $this->dispatch('toast', type: 'info', message: 'Draft Form B dimuat untuk dilanjutkan.');
        $this->bukaFormulir('formB');
    }

    public function viewEntryB(string $id): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->formMPP['formB'] ?? [])->firstWhere('formB_id', $id);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri Form B tidak ditemukan.');
            return;
        }
        $this->viewOnlyB = true;
        $this->hydrateFormBFromEntry($entry, $id);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri Form B terkunci (hanya lihat).');
        $this->bukaFormulir('formB');
    }

    /* ===============================
     | KOSONGKAN FORMULIR
     =============================== */
    public function cancelEditA(): void
    {
        $this->resetFormA();
        $this->editingKeyA = null;
        $this->viewOnlyA = false;
        $this->resetValidation();
        $this->incrementVersion('modal-case-manager-ri');
    }

    public function cancelEditB(): void
    {
        $this->resetFormB();
        $this->editingKeyB = null;
        $this->viewOnlyB = false;
        $this->resetValidation();
        $this->incrementVersion('modal-case-manager-ri');
    }

    /* ===============================
     | HAPUS entri (draft atau final)
     =============================== */
    public function hapusForm(string $tipe, string $id): void
    {
        if (!auth()->user()?->can('ri.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        try {
            DB::transaction(function () use ($tipe, $id) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $list = $fresh['formMPP'][$tipe] ?? [];
                $deletedRow = collect($list)->firstWhere($tipe . '_id', $id);
                $fresh['formMPP'][$tipe] = array_values(array_filter($list, fn($e) => ($e[$tipe . '_id'] ?? null) !== $id));
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->formMPP = $fresh['formMPP'] ?? [];

                $formLabel = $tipe === 'formA' ? 'Form A (Skrining MPP)' : 'Form B (Pelaksanaan MPP)';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus ' . $formLabel . ' — entri ' . ($deletedRow['tanggal'] ?? '-'), 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            if ($tipe === 'formA' && $this->editingKeyA === $id) {
                $this->cancelEditA();
            }
            if ($tipe === 'formB' && $this->editingKeyB === $id) {
                $this->cancelEditB();
            }

            $this->incrementVersion('modal-case-manager-ri');
            $this->dispatch('toast', type: 'success', message: 'Entri dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BUKA KUNCI Form A / Form B — cabut TTD MPP, entri kembali Draft (Gate ri.dokumen.bukaKunci)
     =============================== */
    public function bukaKunciForm(string $tipe, string $id): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }
        try {
            DB::transaction(function () use ($tipe, $id) {
                $this->lockRIRow($this->riHdrNo);
                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $list = $fresh['formMPP'][$tipe] ?? [];
                $index = collect($list)->search(fn($e) => ($e[$tipe . '_id'] ?? null) === $id);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }
                $list[$index]['finalized'] = false;
                $list[$index]['tandaTanganPetugas']['petugasCode'] = '';
                $list[$index]['tandaTanganPetugas']['petugasName'] = '';
                $fresh['formMPP'][$tipe] = array_values($list);
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->formMPP = $fresh['formMPP'] ?? [];
                $formLabel = $tipe === 'formA' ? 'Form A (Skrining MPP)' : 'Form B (Pelaksanaan MPP)';
                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci ' . $formLabel . ' — entri ' . ($list[$index]['tanggal'] ?? '-') . ' oleh ' . $pembukaKunci . ' — TTD MPP dicabut, entri kembali draft', 'MR');
            });
            if ($tipe === 'formA' && $this->editingKeyA === $id) {
                $this->cancelEditA();
            }
            if ($tipe === 'formB' && $this->editingKeyB === $id) {
                $this->cancelEditB();
            }
            $this->incrementVersion('modal-case-manager-ri');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD MPP dicabut, entri kembali Draft.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK per-entri
     =============================== */
    public function cetakFormA(string $id)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $formA = collect($this->formMPP['formA'] ?? [])->firstWhere('formA_id', $id);
        if (!$formA) {
            $this->dispatch('toast', type: 'error', message: 'Data Form A tidak ditemukan.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $dataPasien = $this->findDataMasterPasien($this->regNoPasien);
            $pdf = Pdf::loadView('livewire.cetak.cetak-form-a-print', [
                'identitasRs' => $identitasRs,
                'dataPasien' => $dataPasien,
                'dataDaftarRi' => $this->findDataRI($this->riHdrNo) ?: [],
                'dataFormA' => $formA,
            ])->output();

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak Form A.');
            return response()->streamDownload(fn() => print $pdf, 'form-a-' . $id . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }

    public function cetakFormB(string $id)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $formB = collect($this->formMPP['formB'] ?? [])->firstWhere('formB_id', $id);
        if (!$formB) {
            $this->dispatch('toast', type: 'error', message: 'Data Form B tidak ditemukan.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $dataPasien = $this->findDataMasterPasien($this->regNoPasien);
            $pdf = Pdf::loadView('livewire.cetak.cetak-form-b-print', [
                'identitasRs' => $identitasRs,
                'dataPasien' => $dataPasien,
                'dataDaftarRi' => $this->findDataRI($this->riHdrNo) ?: [],
                'dataFormB' => $formB,
            ])->output();

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak Form B.');
            return response()->streamDownload(fn() => print $pdf, 'form-b-' . $id . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET
     =============================== */
    private function resetFormA(): void
    {
        $this->formA = [
            'formA_id' => '',
            'tipeForm' => 'FormA',
            'tanggal' => '',
            'indentifikasiKasus' => '',
            'assessment' => '',
            'perencanaan' => '',
            'tandaTanganPetugas' => ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'],
        ];
    }

    private function resetFormB(): void
    {
        $this->formB = [
            'formB_id' => '',
            'tipeForm' => 'FormB',
            'formA_id' => '',
            'tanggal' => '',
            'pelaksanaanMonitoring' => '',
            'advokasiKolaborasi' => '',
            'terminasi' => '',
            'tandaTanganPetugas' => ['petugasCode' => '', 'petugasName' => '', 'jabatan' => 'MPP'],
        ];
    }

};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php
        $daftarFormA = $formMPP['formA'] ?? [];
        $daftarFormB = $formMPP['formB'] ?? [];
        $mppCountA = count($daftarFormA);
        $mppCountB = count($daftarFormB);
    @endphp
    <x-modul-dokumen.kartu judul="Case Manager — Manajer Pelayanan Pasien"
        tombol="Isi Form A Baru"
        :nonaktif="$disabled || !$riHdrNo || $isFormLocked">
        <x-slot:deskripsi>Skrining awal &amp; pelaksanaan/monitoring oleh Manajer Pelayanan Pasien selama perawatan.</x-slot:deskripsi>
        <x-slot:badge>
            <x-badge class="shrink-0 whitespace-nowrap" variant="{{ $mppCountA > 0 ? 'success' : 'warning' }}">Form A: {{ $mppCountA }}</x-badge>
            <x-badge class="shrink-0 whitespace-nowrap" variant="{{ $mppCountB > 0 ? 'success' : 'warning' }}">Form B: {{ $mppCountB }}</x-badge>
        </x-slot:badge>

        {{-- ── TABEL EXPANDABLE Form A ── --}}
        <div>
            @if (count($daftarFormA))
                <div class="overflow-auto max-h-[32rem] rounded-2xl border border-hairline dark:border-gray-700">
                    <table class="min-w-full text-sm">
                        <thead class="bg-surface-card dark:bg-gray-800">
                            <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="w-8 px-2 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700"></th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Tanggal</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Identifikasi Kasus</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Petugas (TTD)</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center">Status</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center">Aksi</th>
                            </tr>
                        </thead>
                        @foreach (collect($daftarFormA)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entry)
                            @php
                                $isFinal = $this->entryIsFinal($entry);
                                $rowKey = $entry['formA_id'] ?? '';
                                $petugas = data_get($entry, 'tandaTanganPetugas.petugasName');
                                // Form B milik Form A ini (tampil nested di detail)
                                $relatedFormB = collect($daftarFormB)->where('formA_id', $rowKey)->values();
                            @endphp
                            <tbody wire:key="case-manager-ri-entri-{{ $rowKey ?: $loop->index }}" x-data="{ open: {{ $loop->first ? 'true' : 'false' }} }" class="border-b border-hairline dark:border-gray-700">
                                <tr @click="open = !open"
                                    class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800/60 {{ $editingKeyA && $editingKeyA === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                    <td class="px-2 py-3 text-center align-middle">
                                        <svg class="w-4 h-4 mx-auto transition-transform text-muted" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </td>
                                    <td class="px-4 py-3 font-semibold align-middle text-ink dark:text-gray-100 font-mono">{{ $entry['tanggal'] ?: '-' }}</td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">{{ \Illuminate\Support\Str::limit($entry['indentifikasiKasus'] ?? '', 48) ?: '-' }}</td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        <x-modul-dokumen.status-ttd :nama="$petugas ?? ''" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle">
                                        <x-modul-dokumen.status-entri :final="$isFinal" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                        <x-modul-dokumen.aksi-entri jalur="ri" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                            lanjut="editEntryA"
                                            lihat="viewEntryA"
                                            cetak="cetakFormA"
                                            bukaKunci="bukaKunciForm"
                                            hapus="hapusForm"
                                            argumenAwal="formA"
                                            judulLanjut="Lanjutkan mengisi draft ini"
                                            judulBukaKunci="Buka Kunci Case Manager Form A"
                                            konfirmasiHapus="Hapus Form A ini?" />
                                    </td>
                                </tr>

                                {{-- DETAIL (expand) --}}
                                <tr x-show="open" x-cloak>
                                    <td colspan="6" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                        <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tanggal</dt>
                                                <dd class="mt-0.5 font-mono text-ink dark:text-gray-200">{{ $entry['tanggal'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                                <dd class="mt-0.5">
                                                    <x-modul-dokumen.status-ttd :nama="$petugas ?? ''" :waktu="data_get($entry, 'tandaTanganPetugas.jabatan', 'MPP')" gaya="biasa" />
                                                </dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Identifikasi Kasus</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['indentifikasiKasus'] ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Assessment</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['assessment'] ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Perencanaan</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['perencanaan'] ?: '-' }}</dd>
                                            </div>
                                        </dl>

                                        {{-- ── FORM B (Tindak Lanjut) — nested di bawah Form A induk ── --}}
                                        <div class="pt-4 mt-4 border-t border-hairline dark:border-gray-700">
                                            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                                <span class="text-xs font-semibold tracking-wide uppercase text-muted-soft">
                                                    Form B — Pelaksanaan / Monitoring ({{ $relatedFormB->count() }})
                                                </span>
                                                @if (!$isFormLocked)
                                                    <x-secondary-button type="button" wire:click="tambahFormB('{{ $rowKey }}')"
                                                        title="Tambah Form B untuk Form A ini"><x-ikon nama="tambah" /> Form B</x-secondary-button>
                                                @endif
                                            </div>

                                            @if ($relatedFormB->count())
                                                <div class="space-y-2">
                                                    @foreach ($relatedFormB as $fb)
                                                        @php
                                                            $fbKey = $fb['formB_id'] ?? '';
                                                            $fbFinal = $this->entryIsFinal($fb);
                                                            $fbPetugas = data_get($fb, 'tandaTanganPetugas.petugasName');
                                                        @endphp
                                                        <div class="p-3 border rounded-lg bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700 {{ $editingKeyB && $editingKeyB === $fbKey ? 'ring-1 ring-brand-lime/40' : '' }}">
                                                            <div class="flex flex-wrap items-start justify-between gap-2">
                                                                <div class="min-w-0">
                                                                    <div class="flex items-center gap-2">
                                                                        <span class="font-mono text-sm font-semibold text-ink dark:text-gray-100">{{ $fb['tanggal'] ?: '-' }}</span>
                                                                        <x-modul-dokumen.status-entri :final="$fbFinal" />
                                                                    </div>
                                                                    <p class="mt-1 text-sm text-muted dark:text-gray-400">{{ \Illuminate\Support\Str::limit($fb['pelaksanaanMonitoring'] ?? '', 90) ?: '-' }}</p>
                                                                    <p class="mt-0.5 text-xs text-muted-soft">
                                                                        @if (!empty($fbPetugas)) TTD: {{ $fbPetugas }} @else <span class="text-red-600 dark:text-red-400">Belum TTD</span> @endif
                                                                    </p>
                                                                </div>
                                                                <x-modul-dokumen.aksi-entri jalur="ri" kunci="{{ $fbKey }}" :final="$fbFinal" :terkunci="$isFormLocked"
                                                                    lanjut="editEntryB"
                                                                    lihat="viewEntryB"
                                                                    cetak="cetakFormB"
                                                                    bukaKunci="bukaKunciForm"
                                                                    hapus="hapusForm"
                                                                    argumenAwal="formB"
                                                                    judulLanjut="Lanjutkan mengisi draft ini"
                                                                    judulBukaKunci="Buka Kunci Case Manager Form B"
                                                                    konfirmasiHapus="Hapus Form B ini?" />
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @else
                                                <p class="text-sm text-muted-soft">Belum ada Form B untuk entri ini.</p>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        @endforeach
                    </table>
                </div>
            @else
                <p class="text-sm text-muted dark:text-gray-400">Belum ada entri Form A tersimpan.</p>
            @endif
        </div>
    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-case-manager-ri-{{ $riHdrNo ?? 'init' }}" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="rm-case-manager-ri-{{ $riHdrNo ?? 'init' }}" wireKey="rm-case-manager-ri-{{ $riHdrNo ?? 'init' }}-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Case Manager', 'saveEvent' => 'simpan-case-manager-ri']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:case-manager-ri-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
            wire:key="{{ $this->renderKey('modal-case-manager-ri', [$riHdrNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Case Manager — Manajer Pelayanan Pasien"
                ikon="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"
                :jumlah="$mppCountA + $mppCountB" :readOnly="$isFormLocked">
                Form A &amp; B Manajer Pelayanan Pasien — skrining, rencana pelayanan, dan evaluasinya.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="cm-fa-display-pasien-{{ $riHdrNo ?? 'new' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

    @php
        $formReadOnlyA = $isFormLocked || $viewOnlyA;
        $formReadOnlyB = $isFormLocked || $viewOnlyB;
        // Peta label Form A (untuk referensi read-only di Form B)
        $formALabels = [];
        foreach ($daftarFormA as $fa) {
            $formALabels[$fa['formA_id'] ?? ''] = ($fa['tanggal'] ?? '-') . ' — ' . (data_get($fa, 'tandaTanganPetugas.petugasName') ?: 'Draft');
        }
    @endphp

    @if ($isFormLocked)
        <x-modul-dokumen.banner jenis="terkunci" />
    @endif

    {{-- ══════════════════════════ SECTION A — SKRINING AWAL MPP ══════════════════════════ --}}
    @if ($formulirAktif === 'formA')
    <x-border-form title="Form A — Skrining Awal MPP" align="start" bgcolor="bg-surface-soft">
        {{-- Banner status per-section A --}}
        @if ($viewOnlyA)
            <x-modul-dokumen.banner jenis="lihat" class="mb-3" />
        @elseif ($editingKeyA && !$isFormLocked)
            <x-modul-dokumen.banner jenis="lanjut" class="mb-3" />
        @endif

        <fieldset @disabled($formReadOnlyA) class="space-y-4">
            {{-- Display Pasien --}}

            <div class="flex items-end gap-3">
                <div class="flex-1">
                    <x-input-label value="Tanggal *" />
                    <x-text-input wire:model="formA.tanggal" class="w-full mt-1 font-mono" :disabled="$formReadOnlyA"
                        :error="$errors->has('formA.tanggal')" placeholder="dd/mm/yyyy HH:mm:ss" />
                    <x-input-error :messages="$errors->get('formA.tanggal')" class="mt-1" />
                </div>
                @if (!$formReadOnlyA)
                    <x-now-button wire:click="setTanggalFormA" />
                @endif
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                @foreach ([['key' => 'indentifikasiKasus', 'label' => 'Identifikasi Kasus'], ['key' => 'assessment', 'label' => 'Assessment'], ['key' => 'perencanaan', 'label' => 'Perencanaan']] as $field)
                    <div>
                        <x-input-label value="{{ $field['label'] }} *" />
                        <x-textarea wire:model="formA.{{ $field['key'] }}" :error="$errors->has('formA.' . $field['key'])" class="w-full mt-1" rows="4"
                            placeholder="{{ $field['label'] }}..." />
                        <x-input-error :messages="$errors->get('formA.' . $field['key'])" class="mt-1" />
                    </div>
                @endforeach
            </div>

            {{-- ══ TTD PETUGAS & KUNCI (Form A) ══ --}}
            <x-signature.ttd-petugas :ttd="$formA['tandaTanganPetugas']['petugasName'] ?? ''"
                :code="$formA['tandaTanganPetugas']['petugasCode'] ?? ''" :date="$formA['tanggal'] ?? ''"
                :locked="$formReadOnlyA" :allowClear="false" sign="kunciFormA" clear="hapusTtdA"
                title="Tanda Tangan Petugas (MPP)" nameLabel="Petugas (MPP)" dateLabel="Waktu / Tanggal"
                signLabel="TTD Petugas & Kunci" />
        </fieldset>

        @if (!$formReadOnlyA)
            <p class="mt-2 mb-3 text-xs text-center text-muted">Menandatangani = mengunci entri Form A ini (tidak bisa diubah lagi).</p>
        @endif
    </x-border-form>

    @else
    {{-- ══════ FORM B — dibuka dari baris Form A induknya (Form B = anak Form A) ══════ --}}
    <x-border-form title="Form B — Pelaksanaan, Monitoring, Advokasi, Terminasi" align="start" bgcolor="bg-surface-soft">

        {{-- Banner status per-section B --}}
        @if ($viewOnlyB)
            <x-modul-dokumen.banner jenis="lihat" class="mb-3" />
        @elseif ($editingKeyB && !$isFormLocked)
            <x-modul-dokumen.banner jenis="lanjut" class="mb-3" />
        @endif

        <fieldset @disabled($formReadOnlyB) class="space-y-4">
            <div class="flex items-end gap-3">
                <div class="flex-1">
                    <x-input-label value="Tanggal *" />
                    <x-text-input wire:model="formB.tanggal" class="w-full mt-1 font-mono" :disabled="$formReadOnlyB"
                        :error="$errors->has('formB.tanggal')" placeholder="dd/mm/yyyy HH:mm:ss" />
                    <x-input-error :messages="$errors->get('formB.tanggal')" class="mt-1" />
                </div>
                @if (!$formReadOnlyB)
                    <x-now-button wire:click="setTanggalFormB" />
                @endif
            </div>

            {{-- Referensi Form A (read-only) — otomatis dari entri Form A saat klik "+ Form B" --}}
            <div>
                <x-input-label value="Referensi Form A" />
                <div class="w-full px-3 py-2 mt-1 text-sm border rounded-lg bg-surface-soft border-hairline text-ink dark:bg-gray-800 dark:border-gray-700 dark:text-gray-200">
                    {{ $formALabels[$formB['formA_id'] ?? ''] ?? '(Form A tidak ditemukan)' }}
                </div>
                <x-input-error :messages="$errors->get('formB.formA_id')" class="mt-1" />
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                @foreach ([['key' => 'pelaksanaanMonitoring', 'label' => 'Pelaksanaan & Monitoring'], ['key' => 'advokasiKolaborasi', 'label' => 'Advokasi / Kolaborasi'], ['key' => 'terminasi', 'label' => 'Terminasi']] as $field)
                    <div>
                        {{-- :value (bound) — label "Pelaksanaan & Monitoring" ber-&, kalau lewat value="{{ }}"
                             akan ter-escape dua kali & tampil "&amp;" di layar --}}
                        <x-input-label :value="$field['label'] . ' *'" />
                        <x-textarea wire:model="formB.{{ $field['key'] }}" :error="$errors->has('formB.' . $field['key'])" class="w-full mt-1" rows="4"
                            placeholder="{{ $field['label'] }}..." />
                        <x-input-error :messages="$errors->get('formB.' . $field['key'])" class="mt-1" />
                    </div>
                @endforeach
            </div>

            {{-- ══ TTD PETUGAS & KUNCI (Form B) ══ --}}
            <x-signature.ttd-petugas :ttd="$formB['tandaTanganPetugas']['petugasName'] ?? ''"
                :code="$formB['tandaTanganPetugas']['petugasCode'] ?? ''" :date="$formB['tanggal'] ?? ''"
                :locked="$formReadOnlyB" :allowClear="false" sign="kunciFormB" clear="hapusTtdB"
                title="Tanda Tangan Petugas (MPP)" nameLabel="Petugas (MPP)" dateLabel="Waktu / Tanggal"
                signLabel="TTD Petugas & Kunci" />
        </fieldset>

        @if (!$formReadOnlyB)
            <p class="mt-2 mb-3 text-xs text-center text-muted">Menandatangani = mengunci entri Form B ini (tidak bisa diubah lagi).</p>
        @endif
    </x-border-form>
    @endif

                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :lihat="($formulirAktif === 'formA' ? $viewOnlyA : $viewOnlyB) || $isFormLocked"
                :mengedit="$formulirAktif === 'formA' ? $editingKeyA : $editingKeyB" simpan="simpanFormulirAktif">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong>.
            </x-modul-dokumen.footer>
        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

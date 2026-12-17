<?php
// resources/views/pages/transaksi/rj/emr-rj/modul-dokumen/permintaan-rawat-inap-rj/rm-permintaan-rawat-inap-rj-actions.blade.php
// Surat Permintaan Rawat Inap (RM-08.03) — dokter pemeriksa meminta pasien dirawat inap,
// pasien/keluarga menandatangani "Mengetahui". Port dari Permintaan Rawat Inap UGD.
// Dua TTD (pasien/keluarga & dokter pemeriksa) boleh berurutan bebas. SETIAP TTD menjalankan rules()
// dulu lalu langsung tersimpan; entri baru terkunci setelah keduanya lengkap.

use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\TtdUser;
use App\Support\TtdPasien;

new class extends Component {
    use EmrRJTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;
    /** Nama pasien untuk isian awal penanda tangan. */
    public ?string $regName = null;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-permintaan-rawat-inap-rj'];

    public array $newForm = [
        'tglPermintaan' => '',
        'diagnosis' => '',
        'dpjpId' => '',
        'dpjpName' => '',
        'rencanaTindakan' => '',
        'indikasi' => '',
        'namaPenanda' => '',
        'hubunganPasien' => 'pasien',
        'signaturePasienDate' => '',
        'dokterPemeriksa' => '',
        'dokterPemeriksaCode' => '',
        'dokterPemeriksaDate' => '',
    ];

    public string $signature = '';

    public array $permintaanRawatInapList = [];

    public array $hubunganPasienOptions = [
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

    public ?string $editingKey = null;

    // Layar aktif di modal: 'daftar' (grid entri) atau 'form' (tambah/edit/lihat).
    public string $layar = 'daftar';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->permintaanRawatInapList = is_array($data['permintaanRawatInapRJ'] ?? null) ? $data['permintaanRawatInapRJ'] : [];
        $this->regName = $data['regName'] ?? null;
    }
    public bool $viewOnly = false;

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?int $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-permintaan-rawat-inap-rj']);

        if ($this->rjNo) {
            $data = $this->findDataRJ($this->rjNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrRJStatus($this->rjNo) || $disabled;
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

        $this->resetNewForm();
        $this->signature = '';
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();

        $data = $this->findDataRJ($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->newForm['namaPenanda'] = $this->regName ?? '';
        $this->isFormLocked = $this->checkEmrRJStatus($this->rjNo) || $this->disabled;
        $this->incrementVersion('modal-permintaan-rawat-inap-rj');

        $this->layar = 'daftar';

        $this->dispatch('open-modal', name: "rm-permintaan-rawat-inap-rj-{$this->rjNo}");
    }

    /* ===============================
     | CLOSE
     =============================== */
    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: "rm-permintaan-rawat-inap-rj-{$this->rjNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.tglPermintaan' => 'required|date_format:d/m/Y H:i:s',
            'newForm.diagnosis' => 'required|string|max:1000',
            'newForm.dpjpId' => 'required|string|max:50',
            'newForm.rencanaTindakan' => 'required|string|max:1000',
            'newForm.indikasi' => 'required|string|max:1000',
            'newForm.namaPenanda' => 'required|string|max:200',
            'newForm.hubunganPasien' => 'required|string|max:50',
        ];
    }

    protected function messages(): array
    {
        return [
            'newForm.tglPermintaan.required' => ':attribute wajib diisi.',
            'newForm.tglPermintaan.date_format' => 'Format :attribute harus dd/mm/yyyy HH:mm:ss (cth: 25/06/2026 11:11:16).',
            'newForm.diagnosis.required' => ':attribute wajib diisi.',
            'newForm.diagnosis.max' => ':attribute maksimal :max karakter.',
            'newForm.dpjpId.required' => ':attribute wajib diisi.',
            'newForm.dpjpId.max' => ':attribute maksimal :max karakter.',
            'newForm.rencanaTindakan.required' => ':attribute wajib diisi.',
            'newForm.rencanaTindakan.max' => ':attribute maksimal :max karakter.',
            'newForm.indikasi.required' => ':attribute wajib diisi.',
            'newForm.indikasi.max' => ':attribute maksimal :max karakter.',
            'newForm.namaPenanda.required' => ':attribute wajib diisi.',
            'newForm.namaPenanda.max' => ':attribute maksimal :max karakter.',
            'newForm.hubunganPasien.required' => ':attribute wajib diisi.',
            'newForm.hubunganPasien.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.tglPermintaan' => 'Tanggal/jam permintaan',
            'newForm.diagnosis' => 'Diagnosis',
            'newForm.dpjpId' => 'DPJP',
            'newForm.rencanaTindakan' => 'Rencana tindakan',
            'newForm.indikasi' => 'Alasan/indikasi rawat inap',
            'newForm.namaPenanda' => 'Nama pasien/keluarga',
            'newForm.hubunganPasien' => 'Hubungan dengan pasien',
        ];
    }

    /* ===============================
     | SET TANGGAL SEKARANG
     =============================== */
    public function setNow(string $field): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm[$field] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | LOV DPJP
     =============================== */
    #[On('lov.selected.dpjp-permintaan-rawat-inap-rj')]
    public function onDpjpSelected(string $target, array $payload): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['dpjpId'] = (string) ($payload['dr_id'] ?? '');
        $this->newForm['dpjpName'] = (string) ($payload['dr_name'] ?? '');
        $this->resetValidation('newForm.dpjpId');
    }

    #[On('lov.cleared.dpjp-permintaan-rawat-inap-rj')]
    public function onDpjpCleared(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['dpjpId'] = '';
        $this->newForm['dpjpName'] = '';
    }

    /* ===============================
     | SIGNATURE (pasien/keluarga)
     =============================== */
    public function setSignature(string $dataUrl): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->signature = TtdPasien::simpan($dataUrl, $this->regNo);   // gambar ke RSTXN_TTDS; di sini cukup referensi "TTD:<no>"
        $this->newForm['signaturePasienDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        // Isian dicek dulu. Kalau belum lengkap, TTD pasien tetap disimpan sebagai draft —
        // pasien/keluarga bisa sudah pergi saat isian dibenahi.
        try {
            $this->validateWithToast();
        } catch (ValidationException $e) {
            $this->simpanDraftTanpaKunci('TTD Pasien/Keluarga (isian belum lengkap)');
            throw $e;
        }

        $this->simpanTtd('Pasien/Keluarga');
    }

    public function clearSignature(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->signature = '';
        $this->newForm['signaturePasienDate'] = '';
        $this->incrementVersion('modal-permintaan-rawat-inap-rj');
    }

    /* ===============================
     | TTD DOKTER PEMERIKSA
     =============================== */
    public function ttdDokterPemeriksa(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if (!auth()->user()->hasAnyRole(['Dokter', 'Admin'])) {
            $this->dispatch('toast', type: 'error', message: 'Surat permintaan rawat inap hanya dapat ditandatangani dokter.');
            return;
        }

        // Isian dicek SEBELUM stempel: gagal = dokter belum TTD, tak ada stempel yang perlu dicabut.
        $this->validateWithToast();

        $stempelLama = [
            'dokterPemeriksa' => $this->newForm['dokterPemeriksa'],
            'dokterPemeriksaCode' => $this->newForm['dokterPemeriksaCode'],
            'dokterPemeriksaDate' => $this->newForm['dokterPemeriksaDate'],
        ];
        $this->newForm['dokterPemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->newForm['dokterPemeriksaCode'] = auth()->user()->myuser_code ?? '';
        $this->newForm['dokterPemeriksaDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        if (!$this->simpanTtd('Dokter Pemeriksa')) {
            $this->newForm = array_replace($this->newForm, $stempelLama);
        }
    }

    /** Cabut TTD dokter dari draft (belum terkunci); tersimpan lewat Simpan Draft. */
    public function hapusTtdDokterPemeriksa(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['dokterPemeriksa'] = '';
        $this->newForm['dokterPemeriksaCode'] = '';
        $this->newForm['dokterPemeriksaDate'] = '';
        $this->incrementVersion('modal-permintaan-rawat-inap-rj');
    }

    /** Kedua TTD (pasien/keluarga & dokter pemeriksa) sudah ada di form? */
    private function semuaTtdTerisi(): bool
    {
        return filled($this->signature) && filled($this->newForm['dokterPemeriksa'] ?? null);
    }

    /**
     * Simpan entri sesudah salah satu TTD diberikan; kunci otomatis bila keduanya lengkap.
     * Isian sudah divalidasi pemanggil. false = gagal simpan (toast sudah dikirim).
     */
    private function simpanTtd(string $label): bool
    {
        $finalized = $this->semuaTtdTerisi();
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, $finalized, 'TTD ' . $label . ($finalized ? ' + Kunci' : ''));
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: $e instanceof \RuntimeException ? $e->getMessage() : 'Gagal menyimpan TTD: ' . $e->getMessage());
            return false;
        }

        if ($finalized) {
            $this->cancelEdit();
            $this->dispatch('toast', type: 'success', message: 'TTD pasien/keluarga dan dokter pemeriksa lengkap — surat permintaan rawat inap terkunci.');
        } else {
            $this->editingKey = $key;   // tetap di formulir, entri kini berupa draft tersimpan
            $menunggu = filled($this->signature) ? 'dokter pemeriksa' : 'pasien/keluarga';
            $this->dispatch('toast', type: 'success', message: 'TTD ' . $label . ' tersimpan. Surat terkunci otomatis setelah TTD ' . $menunggu . '.');
            $this->incrementVersion('modal-permintaan-rawat-inap-rj');
        }

        return true;
    }

    /** Simpan isi form sebagai draft (tak terkunci) dan tetap di formulir; untuk TTD yang tertahan isian. */
    private function simpanDraftTanpaKunci(string $logVerb): void
    {
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, $logVerb);
            $this->editingKey = $key;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan TTD: ' . $e->getMessage());
        }
        $this->incrementVersion('modal-permintaan-rawat-inap-rj');
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    public function entryIsFinal(array $e): bool
    {
        return array_key_exists('finalized', $e) ? (bool) $e['finalized'] : !empty($e['dokterPemeriksa']);
    }

    /** Isian awal Diagnosis dari EMR RJ: daftar ICD-10 + diagnosis teks bebas. */
    private function diagnosisDariEmr(array $data): string
    {
        $baris = collect($data['diagnosis'] ?? [])
            ->map(fn($dx) => trim(($dx['icdX'] ?? '') . ' ' . ($dx['diagDesc'] ?? '')))
            ->filter();
        $diagnosisBebas = trim((string) ($data['diagnosisFreeText'] ?? ''));
        if ($diagnosisBebas !== '') {
            $baris->push($diagnosisBebas);
        }
        return $baris->implode("\n");
    }

    private function buildEntry(string $key, bool $finalized): array
    {
        return [
            'tglPermintaan' => $this->newForm['tglPermintaan'] ?? '',
            'diagnosis' => $this->newForm['diagnosis'] ?? '',
            'dpjpId' => $this->newForm['dpjpId'] ?? '',
            'dpjpName' => $this->newForm['dpjpName'] ?? '',
            'rencanaTindakan' => $this->newForm['rencanaTindakan'] ?? '',
            'indikasi' => $this->newForm['indikasi'] ?? '',
            'namaPenanda' => $this->newForm['namaPenanda'] ?? '',
            'hubunganPasien' => $this->newForm['hubunganPasien'] ?? 'pasien',
            'signature' => $this->signature,
            'signaturePasienDate' => filled($this->signature) ? ($this->newForm['signaturePasienDate'] ?? '') : '',
            'signatureDate' => $key,
            // Stempel dokter ikut tersimpan walau masih draft: TTD boleh berurutan bebas.
            'dokterPemeriksa' => $this->newForm['dokterPemeriksa'] ?? '',
            'dokterPemeriksaCode' => $this->newForm['dokterPemeriksaCode'] ?? '',
            'dokterPemeriksaDate' => $this->newForm['dokterPemeriksaDate'] ?? '',
            'finalized' => $finalized,
        ];
    }

    private function persistEntry(string $key, bool $finalized, string $logVerb): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb) {
            $this->lockRJRow($this->rjNo);

            $data = $this->findDataRJ($this->rjNo);
            if (empty($data)) {
                throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($data['permintaanRawatInapRJ']) || !is_array($data['permintaanRawatInapRJ'])) {
                $data['permintaanRawatInapRJ'] = [];
            }

            $list = $data['permintaanRawatInapRJ'];
            $idx = collect($list)->search(fn($it) => ($it['signatureDate'] ?? '') === $key);
            if ($idx === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$idx] = $entry;
            }
            $data['permintaanRawatInapRJ'] = array_values($list);

            $this->updateJsonRJ($this->rjNo, $data);
            $this->muatDariDokumen($data);

            $this->appendAdminLogRJ((int) $this->rjNo, $logVerb . ' Surat Permintaan Rawat Inap RJ — DPJP "' . ($entry['dpjpName'] ?: '-') . '" (' . $key . ')', 'MR');
        });
    }

    /* ===============================
     | SIMPAN DRAFT
     =============================== */
    public function saveDraft(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if (trim($this->newForm['diagnosis'] ?? '') === '') {
            $this->dispatch('toast', type: 'error', message: 'Diagnosis wajib diisi untuk menyimpan draft.');
            return;
        }

        // Kedua TTD sudah ada (mis. TTD pasien tadi tertahan isian yang belum lengkap):
        // simpan = melengkapi, jadi rules() aktif lalu kunci.
        if ($this->semuaTtdTerisi()) {
            $this->validateWithToast();
            $this->simpanTtd('Pasien/Keluarga & Dokter Pemeriksa');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->cancelEdit();
            $this->dispatch('toast', type: 'success', message: 'Draft tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    /* ===============================
     | EDIT / LIHAT / BATAL entri
     =============================== */
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        $this->newForm = [
            'tglPermintaan' => $entry['tglPermintaan'] ?? '',
            'diagnosis' => $entry['diagnosis'] ?? '',
            'dpjpId' => $entry['dpjpId'] ?? '',
            'dpjpName' => $entry['dpjpName'] ?? '',
            'rencanaTindakan' => $entry['rencanaTindakan'] ?? '',
            'indikasi' => $entry['indikasi'] ?? '',
            'namaPenanda' => $entry['namaPenanda'] ?? '',
            'hubunganPasien' => $entry['hubunganPasien'] ?? 'pasien',
            'signaturePasienDate' => $entry['signaturePasienDate'] ?? '',
            'dokterPemeriksa' => $entry['dokterPemeriksa'] ?? '',
            'dokterPemeriksaCode' => $entry['dokterPemeriksaCode'] ?? '',
            'dokterPemeriksaDate' => $entry['dokterPemeriksaDate'] ?? '',
        ];
        $this->signature = $entry['signature'] ?? '';
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-permintaan-rawat-inap-rj');
    }

    public function editEntry(string $key): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->permintaanRawatInapList)->firstWhere('signatureDate', $key);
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

    public function viewEntry(string $key): void
    {
        $entry = collect($this->permintaanRawatInapList)->firstWhere('signatureDate', $key);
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
        $this->resetNewForm();
        $this->newForm['namaPenanda'] = $this->regName ?? '';
        $this->signature = '';
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-permintaan-rawat-inap-rj');
    }

    /** Layar formulir sedang tampil? Saat terkunci, formulir tak pernah dirender. */
    public function diForm(): bool
    {
        return !$this->isFormLocked && ($this->viewOnly || $this->editingKey !== null || $this->layar === 'form');
    }

    /** Buka formulir kosong untuk entri baru, Diagnosis terisi dari EMR RJ. */
    public function tambahEntri(): void
    {
        if ($this->isFormLocked || $this->disabled) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah entri.');
            return;
        }
        $this->cancelEdit();     // kosongkan formulir (sekaligus balik ke daftar)…
        $this->newForm['tglPermintaan'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->newForm['diagnosis'] = $this->diagnosisDariEmr($this->findDataRJ($this->rjNo) ?: []);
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
    public function cetak(string $signatureDate)
    {
        $entry = collect($this->permintaanRawatInapList)->firstWhere('signatureDate', $signatureDate);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Data formulir tidak ditemukan.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $pasienData = $this->findDataMasterPasien($this->regNo ?? '');
            $pasien = $pasienData['pasien'] ?? [];

            if (!empty($pasien['tglLahir'])) {
                try {
                    $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])->diff(Carbon::now(config('app.timezone')))->format('%y Thn, %m Bln %d Hr');
                } catch (\Throwable) {
                    $pasien['thn'] = '-';
                }
            }

            $data = array_merge($pasien, [
                'form' => $entry,
                'identitasRs' => $identitasRs,
                'ttdDokterPath' => TtdUser::pathBerkasDariKode($entry['dokterPemeriksaCode'] ?? null),
            ]);

            set_time_limit(300);

            $pdf = Pdf::loadView('pages.components.modul-dokumen.rj.permintaan-rawat-inap.cetak-permintaan-rawat-inap-print', ['data' => $data])->setPaper('A4');

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak surat permintaan rawat inap.');
            return response()->streamDownload(fn() => print $pdf->output(), 'permintaan-rawat-inap-rj-' . ($pasien['regNo'] ?? $this->rjNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HAPUS
     =============================== */
    public function hapus(string $signatureDate): void
    {
        if (!auth()->user()?->can('rj.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($signatureDate) {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo);
                if (empty($data) || !isset($data['permintaanRawatInapRJ'])) {
                    throw new \RuntimeException('Data formulir tidak ditemukan.');
                }

                $data['permintaanRawatInapRJ'] = collect($data['permintaanRawatInapRJ'])
                    ->reject(fn($item) => ($item['signatureDate'] ?? '') === $signatureDate)
                    ->values()
                    ->toArray();

                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                $this->appendAdminLogRJ((int) $this->rjNo, 'Hapus Surat Permintaan Rawat Inap RJ — ' . $signatureDate, 'MR');
            });

            $this->incrementVersion('modal-permintaan-rawat-inap-rj');
            $this->dispatch('toast', type: 'success', message: 'Surat permintaan rawat inap berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BUKA KUNCI
     =============================== */
    public function bukaKunci(string $signatureDate): void
    {
        if (!auth()->user()?->can('rj.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }

        try {
            DB::transaction(function () use ($signatureDate) {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo);
                if (empty($data) || !isset($data['permintaanRawatInapRJ'])) {
                    throw new \RuntimeException('Data formulir tidak ditemukan.');
                }

                $list = $data['permintaanRawatInapRJ'];
                $idx = collect($list)->search(fn($it) => ($it['signatureDate'] ?? '') === $signatureDate);
                if ($idx === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $list[$idx]['finalized'] = false;
                $list[$idx]['dokterPemeriksa'] = '';
                $list[$idx]['dokterPemeriksaCode'] = '';
                $list[$idx]['dokterPemeriksaDate'] = '';

                $data['permintaanRawatInapRJ'] = $list;

                $this->updateJsonRJ($this->rjNo, $data);
                $this->muatDariDokumen($data);

                $pelaku = auth()->user()->myuser_name ?? auth()->user()->name ?? 'unknown';
                $this->appendAdminLogRJ((int) $this->rjNo, 'Buka Kunci Surat Permintaan Rawat Inap RJ — ' . $signatureDate . ' oleh ' . $pelaku, 'MR');
            });

            $this->incrementVersion('modal-permintaan-rawat-inap-rj');
            $this->dispatch('toast', type: 'success', message: 'Kunci entri dibuka — TTD dokter pemeriksa dicabut, TTD pasien/keluarga dipertahankan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET
     =============================== */
    private function resetNewForm(): void
    {
        $this->newForm = [
            'tglPermintaan' => '',
            'diagnosis' => '',
            'dpjpId' => '',
            'dpjpName' => '',
            'rencanaTindakan' => '',
            'indikasi' => '',
            'namaPenanda' => '',
            'hubunganPasien' => 'pasien',
            'signaturePasienDate' => '',
            'dokterPemeriksa' => '',
            'dokterPemeriksaCode' => '',
            'dokterPemeriksaDate' => '',
        ];
        $this->layar = 'daftar';   // mengosongkan formulir = kembali ke daftar
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->permintaanRawatInapList = [];
        $this->resetNewForm();
        $this->signature = '';
        $this->editingKey = null;
        $this->viewOnly = false;
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline) ══ --}}
    @php
        $permintaanRawatInapUrut = collect($permintaanRawatInapList)
            ->sortByDesc(fn($entri) => strtotime(strtr(($entri['tglPermintaan'] ?? '') ?: ($entri['signatureDate'] ?? ''), '/', '-')))
            ->values()
            ->all();
    @endphp

    <x-modul-dokumen.kartu judul="Surat Permintaan Rawat Inap"
        :jumlah="count($permintaanRawatInapList ?? [])"
        satuan="surat"
        :nonaktif="$disabled || !$rjNo">
        <x-slot:deskripsi>Permintaan dokter pemeriksa agar pasien dirawat inap — diagnosis, DPJP, rencana tindakan, dan indikasi rawat inap, diketahui pasien/keluarga.</x-slot:deskripsi>
        <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
            <table class="min-w-full text-sm">
                <thead class="bg-surface-card dark:bg-gray-800">
                    <tr class="text-xs font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                        <th class="px-3 py-2 border-b">Tanggal</th>
                        <th class="px-3 py-2 border-b">DPJP</th>
                        <th class="px-3 py-2 border-b">Dokter Pemeriksa</th>
                        <th class="px-3 py-2 border-b text-center">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (array_slice($permintaanRawatInapUrut, 0, 3) as $entry)
                        <tr class="border-b border-hairline dark:border-gray-700">
                            <td class="px-3 py-2 text-muted dark:text-gray-400">{{ ($entry['tglPermintaan'] ?? '') ?: ($entry['signatureDate'] ?? '-') }}</td>
                            <td class="px-3 py-2 font-medium text-ink dark:text-gray-200">
                                {{ Str::limit(($entry['dpjpName'] ?? '') ?: '-', 50) }}
                            </td>
                            <td class="px-3 py-2 text-muted dark:text-gray-400">
                                <x-modul-dokumen.status-ttd :nama="$entry['dokterPemeriksa'] ?? ''" gaya="polos" />
                            </td>
                            <td class="px-3 py-2 text-center">
                                <x-modul-dokumen.status-entri :final="$this->entryIsFinal($entry)" />
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-3 py-6 text-center text-muted-soft">Belum ada data tersimpan</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-permintaan-rawat-inap-rj-{{ $rjNo ?? 'init' }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full"
            wire:key="{{ $this->renderKey('modal-permintaan-rawat-inap-rj', [$rjNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Surat Permintaan Rawat Inap"
                ikon="M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="RJ" :jumlah="count($permintaanRawatInapList ?? [])" :readOnly="$isFormLocked">
                Permintaan dokter pemeriksa agar pasien dirawat inap, diketahui pasien/keluarga
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                    wire:key="pri-rj-display-pasien-{{ $rjNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    <div
                        class="{{ $this->diForm() ? 'p-6 sm:p-8 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700' : '' }} space-y-6">

                        @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                        @if ($isFormLocked)
                            <x-modul-dokumen.banner jenis="terkunci" />
                        @endif

                        @if ($viewOnly)
                            <x-modul-dokumen.banner jenis="lihat" />
                        @elseif ($editingKey && !$isFormLocked)
                            <x-modul-dokumen.banner jenis="lanjut" />
                        @endif

                        @if ($this->diForm())
                        {{-- ══ TANGGAL & DPJP ══ --}}
                        <section>
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div>
                                    <x-input-label value="Tanggal / Jam Permintaan *" class="mb-1" />
                                    <div class="flex items-center gap-2">
                                        <x-text-input wire:model.live="newForm.tglPermintaan" placeholder="dd/mm/yyyy HH:mm:ss"
                                            :error="$errors->has('newForm.tglPermintaan')" :disabled="$formReadOnly"
                                            class="w-full" />
                                        @if (!$formReadOnly)
                                            <x-now-button wire:click="setNow('tglPermintaan')" :disabled="$formReadOnly" />
                                        @endif
                                    </div>
                                    <x-input-error :messages="$errors->get('newForm.tglPermintaan')" class="mt-1" />
                                </div>
                                <div>
                                    <livewire:lov.dokter.lov-dokter target="dpjp-permintaan-rawat-inap-rj" label="DPJP Rawat Inap *"
                                        placeholder="Ketik nama/kode dokter..." :initialDrId="$newForm['dpjpId'] ?: null"
                                        :disabled="$formReadOnly"
                                        wire:key="lov-dpjp-pri-rj-{{ $rjNo }}-{{ $renderVersions['modal-permintaan-rawat-inap-rj'] ?? 0 }}" />
                                    <x-input-error :messages="$errors->get('newForm.dpjpId')" class="mt-1" />
                                </div>
                            </div>
                        </section>

                        {{-- ══ DIAGNOSIS, RENCANA TINDAKAN, INDIKASI ══ --}}
                        <section class="pt-6 border-t border-hairline dark:border-gray-700">
                            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                <div>
                                    <x-input-label value="Diagnosis *" class="mb-1" />
                                    <x-textarea wire:model.live="newForm.diagnosis" :error="$errors->has('newForm.diagnosis')" rows="4"
                                        placeholder="Terisi dari diagnosis EMR RJ, boleh disunting..."
                                        :disabled="$formReadOnly" class="w-full" />
                                    <x-input-error :messages="$errors->get('newForm.diagnosis')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Rencana Tindakan *" class="mb-1" />
                                    <x-textarea wire:model.live="newForm.rencanaTindakan" :error="$errors->has('newForm.rencanaTindakan')" rows="4"
                                        placeholder="Mis. MRS, observasi, rencana operasi..."
                                        :disabled="$formReadOnly" class="w-full" />
                                    <x-input-error :messages="$errors->get('newForm.rencanaTindakan')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Alasan / Indikasi Rawat Inap *" class="mb-1" />
                                    <x-textarea wire:model.live="newForm.indikasi" :error="$errors->has('newForm.indikasi')" rows="4"
                                        placeholder="Mis. observasi ketat, terapi parenteral..."
                                        :disabled="$formReadOnly" class="w-full" />
                                    <x-input-error :messages="$errors->get('newForm.indikasi')" class="mt-1" />
                                </div>
                            </div>
                        </section>

                        {{-- ══ TANDA TANGAN ══ --}}
                        <section class="pt-6 space-y-4 border-t border-hairline dark:border-gray-700">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-200">
                                Tanda Tangan
                            </h3>
                            <p class="text-sm text-muted dark:text-gray-400">
                                Pasien/keluarga dan dokter pemeriksa boleh tanda tangan lebih dulu yang mana saja. Isian diperiksa setiap kali TTD;
                                surat <strong>terkunci otomatis</strong> setelah keduanya lengkap.
                            </p>

                            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                                {{-- Pasien / Keluarga (Mengetahui) --}}
                                <div class="flex flex-col">
                                    <div
                                        class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                        Mengetahui, Pasien / Keluarga
                                    </div>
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
                                        <x-input-label value="Nama Pasien / Keluarga *" class="mb-1" />
                                        <x-text-input wire:model.live="newForm.namaPenanda" :error="$errors->has('newForm.namaPenanda')"
                                            placeholder="Nama penanda tangan..." :disabled="$formReadOnly"
                                            class="w-full" />
                                        <x-input-error :messages="$errors->get('newForm.namaPenanda')" class="mt-1" />
                                    </div>

                                    <div class="mt-2">
                                        <x-input-label value="Hubungan dengan Pasien *" class="mb-1" />
                                        <x-select-input wire:model.live="newForm.hubunganPasien" :error="$errors->has('newForm.hubunganPasien')"
                                            :disabled="$formReadOnly" class="w-full">
                                            @foreach ($hubunganPasienOptions as $opt)
                                                <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('newForm.hubunganPasien')" class="mt-1" />
                                    </div>

                                    @if (!empty($signature))
                                        <p class="mt-2 text-sm"><span class="text-muted">Waktu TTD:</span>
                                            <span class="font-semibold text-ink dark:text-gray-200">{{ ($newForm['signaturePasienDate'] ?? '') ?: ($editingKey ?: '-') }}</span></p>
                                    @endif
                                </div>

                                {{-- Dokter Pemeriksa --}}
                                <div class="flex flex-col">
                                    <div
                                        class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                        Dokter Pemeriksa
                                    </div>
                                    <x-signature.ttd-petugas :framed="false"
                                        :ttd="$newForm['dokterPemeriksa'] ?? ''" :code="$newForm['dokterPemeriksaCode'] ?? ''"
                                        :date="$newForm['dokterPemeriksaDate'] ?? ''" :locked="$formReadOnly"
                                        :canSign="auth()->user()?->hasAnyRole(['Dokter', 'Admin'])"
                                        sign="ttdDokterPemeriksa" clear="hapusTtdDokterPemeriksa"
                                        nameLabel="Nama Dokter Pemeriksa" signLabel="TTD Dokter Pemeriksa" />
                                </div>
                            </div>
                        </section>
                        @endif

                        {{-- ══ DAFTAR TERSIMPAN ══ --}}
                        @unless ($this->diForm())
                            <x-modul-dokumen.tabel-daftar :kolom="['', 'Tanggal', 'DPJP', 'Dokter Pemeriksa (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center']">
                                    @forelse ($permintaanRawatInapUrut as $entry)
                                        @php
                                            $entry = array_replace([
                                                'tglPermintaan' => '', 'diagnosis' => '', 'dpjpId' => '', 'dpjpName' => '',
                                                'rencanaTindakan' => '', 'indikasi' => '', 'namaPenanda' => '', 'hubunganPasien' => '',
                                                'dokterPemeriksa' => '', 'dokterPemeriksaCode' => '', 'dokterPemeriksaDate' => '',
                                                'signature' => '', 'signatureDate' => '', 'signaturePasienDate' => '',
                                            ], $entry);
                                            $isFinal = $this->entryIsFinal($entry);
                                            $rowKey = $entry['signatureDate'] ?? '';
                                            $hubLabel = collect($hubunganPasienOptions)->firstWhere('value', $entry['hubunganPasien'] ?? '')['label'] ?? ($entry['hubunganPasien'] ?? '');
                                        @endphp
                                        <tbody x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                                            <tr @click="open = !open"
                                                class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800 {{ $editingKey && $editingKey === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                                <td class="px-2 py-3 text-center align-middle">
                                                    <svg class="w-4 h-4 mx-auto text-muted transition-transform" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                    </svg>
                                                </td>
                                                <td class="px-4 py-3 align-middle text-sm tabular-nums text-muted dark:text-gray-400">
                                                    {{ $entry['tglPermintaan'] ?: ($rowKey ?: '-') }}
                                                </td>
                                                <td class="px-4 py-3 align-middle font-semibold text-ink dark:text-gray-100">
                                                    {{ Str::limit($entry['dpjpName'] ?: '(DPJP belum dipilih)', 50) }}
                                                </td>
                                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                                    <x-modul-dokumen.status-ttd :nama="$entry['dokterPemeriksa']" />
                                                </td>
                                                <td class="px-4 py-3 align-middle text-center">
                                                    <x-modul-dokumen.status-entri :final="$isFinal" />
                                                </td>
                                                <td class="px-4 py-3 align-middle text-center whitespace-nowrap" @click.stop>
                                                    <x-modul-dokumen.aksi-entri jalur="rj" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                                        :cetakHanyaFinal="true"
                                                        pesanBukaKunci="Yakin buka kunci entri ini? TTD dokter pemeriksa akan dicabut."
                                                        konfirmasiHapus="Yakin hapus surat permintaan rawat inap ini?" />
                                                </td>
                                            </tr>

                                            {{-- DETAIL (expand) --}}
                                            <tr x-show="open" x-cloak>
                                                <td colspan="6" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                                    <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                                        <div class="md:col-span-2">
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Diagnosis</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['diagnosis'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Rencana Tindakan</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['rencanaTindakan'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Alasan / Indikasi Rawat Inap</dt>
                                                            <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['indikasi'] ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Pasien / Keluarga</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['namaPenanda'] ?: '-' }}@if ($hubLabel) <span class="text-muted">({{ $hubLabel }})</span>@endif</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">TTD Pasien / Keluarga</dt>
                                                            <dd class="mt-0.5">
                                                                <x-modul-dokumen.status-ttd :sudah="!empty($entry['signature'])" :waktu="$entry['signaturePasienDate'] ?: ($entry['signatureDate'] ?: '-')" gaya="biasa" />
                                                            </dd>
                                                        </div>
                                                    </dl>
                                                </td>
                                            </tr>
                                        </tbody>
                                    @empty
                                        <x-modul-dokumen.baris-kosong :kolom="6" />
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
                TTD pasien/keluarga dan dokter pemeriksa boleh berurutan bebas — surat <strong>terkunci otomatis</strong> setelah keduanya lengkap.
            </x-modul-dokumen.footer>

        </div>
    </x-modal>
</div>

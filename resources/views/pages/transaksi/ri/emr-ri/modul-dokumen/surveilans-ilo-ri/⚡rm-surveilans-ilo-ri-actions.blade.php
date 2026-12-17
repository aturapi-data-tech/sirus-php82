<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/surveilans-ilo-ri/rm-surveilans-ilo-ri-actions.blade.php
// Surveilans HAIs — Infeksi Luka Operasi (ILO/SSI), Formulir Surveilans HIPPII F/011/001/R/03.
// Multi-entri: Draft → TTD (kunci) → Lihat/Cetak → Buka Kunci/Hapus. Disimpan di datadaftarri_json.

use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\DpjpUtamaRI;
use App\Support\Options\SurveilansHaisOptions;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\TtdUser;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-surveilans-ilo-ri'];

    /** Key penyimpanan di datadaftarri_json */
    private string $jsonKey = 'surveilansIloRI';

    public array $newForm = [];
    /** Nama DPJP Utama, dihitung sekali saat open dari dokumen (bukan menahan dokumennya). */
    public string $dpjpUtama = '';

    public array $entriList = [];

    /** Baris staging pemakaian antibiotik sebelum masuk daftar. */
    public array $barisObat = [
        'namaObat' => '',
        'tglMulai' => '',
        'tglSelesai' => '',
        'dosis' => '',
        'rute' => '',
        'indikasi' => '',
    ];

    /** Baris staging hasil kultur/pemeriksaan per daftar (key = nama list di $newForm). */
    public array $barisKultur = [];

    public ?string $editingKey = null;

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->entriList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }
    public bool $viewOnly = false;

    /* ===============================
     | DEFAULT FORM
     =============================== */
    public function defaultForm(): array
    {
        $paramKosong = array_fill_keys(array_keys(SurveilansHaisOptions::PARAM_PEMANTAUAN_ILO), false);

        return [
            // ── Data dasar surveilans ──
            'tanggal' => '',
            'diagnosisAkhir' => '',
            'faktorRisiko' => array_fill_keys(array_keys(SurveilansHaisOptions::FAKTOR_RISIKO), false),

            // ── Data operasi ──
            'operasi' => '',
            'tanggalOperasi' => '',
            'tindakanOperasi' => '',
            'dokterOperator' => '',
            'dokterKonsultan' => '',
            'emergensi' => '',
            'jenisOperasi' => '',
            'anestesiUmum' => '',
            'kamarOperasi' => '',
            'rondeKe' => '',
            'implan' => '',
            'trauma' => '',
            'pendekatanEndoskopi' => '',
            'prosedurMultipel' => '',
            'lamaOperasiJam' => '',
            'lamaOperasiMenit' => '',
            'asaScore' => '',
            'penanggungJawabKamarOperasi' => '',

            // ── Pemantauan luka operasi (hari ke-1 s/d 17) ──
            'pemantauan' => array_fill(0, SurveilansHaisOptions::HARI_PEMANTAUAN_ILO, $paramKosong),

            // ── Kultur ──
            'kulturHasil' => [],

            // ── Antibiotik ──
            'antibiotik' => [],

            // ── Penutup ──
            'dokterMerawat' => '',
            'catatan' => '',
            'ttd' => '',
            'ttdCode' => '',
            'ttdDate' => '',
        ];
    }

    /* ===============================
     | MOUNT / MODAL
     =============================== */
    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->disabled = $disabled;
        $this->newForm = $this->defaultForm();
        $this->barisObat = $this->defaultBarisObat();
        $this->barisKultur = $this->defaultBarisKultur();
        $this->registerAreas(['modal-surveilans-ilo-ri']);

        if ($this->riHdrNo) {
            $data = $this->findDataRI($this->riHdrNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $disabled;
            }
        }
    }

    public function openModal(): void
    {
        if (!$this->riHdrNo || $this->disabled || !$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah entri.');
            return;
        }

        $this->cancelEdit();
        $this->bukaFormulir();
    }

    /** Daftar dibaca ulang dari DB: petugas lain bisa saja sudah menambah, mengubah, atau mengunci entri. */
    private function bacaUlangDokumen(): bool
    {
        $data = $this->findDataRI($this->riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        $this->dpjpUtama = DpjpUtamaRI::nama($data);
        $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled;

        return true;
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, lanjutan draft, atau hanya lihat). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: "rm-surveilans-ilo-ri-{$this->riHdrNo}");
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('surveilans-ilo-ri-bersih');
        $this->dispatch('close-modal', name: "rm-surveilans-ilo-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | VALIDASI (minimal)
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.tanggal' => 'required|date_format:d/m/Y H:i:s',
            'newForm.tanggalOperasi' => 'required|date_format:d/m/Y H:i:s',
            'newForm.tindakanOperasi' => 'nullable|string|max:500',
            'newForm.catatan' => 'nullable|string|max:2000',
        ];
    }

    protected function messages(): array
    {
        return [
            'newForm.tanggal.required' => ':attribute wajib diisi.',
            'newForm.tanggal.date_format' => 'Format :attribute harus dd/mm/yyyy HH:mm:ss.',
            'newForm.tanggalOperasi.required' => ':attribute wajib diisi.',
            'newForm.tanggalOperasi.date_format' => 'Format :attribute harus dd/mm/yyyy HH:mm:ss.',
            'newForm.tindakanOperasi.max' => ':attribute maksimal :max karakter.',
            'newForm.catatan.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.tanggal' => 'Tanggal/jam surveilans',
            'newForm.tanggalOperasi' => 'Tanggal/jam operasi',
            'newForm.tindakanOperasi' => 'Tindakan operasi',
            'newForm.catatan' => 'Catatan',
        ];
    }

    /* ===============================
     | HELPER FORM
     =============================== */
    private function resetNewForm(): void
    {
        $this->newForm = $this->defaultForm();
        $this->barisObat = $this->defaultBarisObat();
        $this->barisKultur = $this->defaultBarisKultur();
    }

    /**
     * Isi awal baris TTD dengan DPJP Utama dari Leveling Dokter — hanya bila masih
     * kosong, supaya nilai yang sudah diketik/diganti petugas tidak tertimpa.
     */
    private function isiDpjpUtamaBilaKosong(): void
    {
        if (filled($this->newForm['dokterMerawat'] ?? null)) {
            return;
        }

        $this->newForm['dokterMerawat'] = $this->dpjpUtama;
    }

    public function setNow(string $path): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $form = $this->newForm;
        data_set($form, $path, Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'));
        $this->newForm = $form;
    }

    public function entryIsFinal(array $entri): bool
    {
        return array_key_exists('finalized', $entri) ? (bool) $entri['finalized'] : !empty($entri['ttd']);
    }

    private function adaIsiInti(): bool
    {
        return filled($this->newForm['tanggal'] ?? null)
            || filled($this->newForm['tanggalOperasi'] ?? null)
            || filled($this->newForm['tindakanOperasi'] ?? null);
    }

    private function buildEntry(string $key, bool $finalized): array
    {
        $entry = array_replace_recursive($this->defaultForm(), $this->newForm);
        $entry['createdAt'] = $key;
        $entry['finalized'] = $finalized;

        return $entry;
    }

    // Semua daftar berbaris SELALU diambil dari DB (bukan dari layar); $daftar diubah lewat $ubahRows, supaya
    // baris yang baru ditambahkan petugas lain di formulir yang sama tidak tertimpa.
    private function persistEntry(string $key, bool $finalized, string $logVerb, string $daftar = '', ?callable $ubahRows = null): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb, $daftar, $ubahRows) {
            $this->lockRIRow($this->riHdrNo);

            $fresh = $this->findDataRI($this->riHdrNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($fresh[$this->jsonKey]) || !is_array($fresh[$this->jsonKey])) {
                $fresh[$this->jsonKey] = [];
            }

            $list = $fresh[$this->jsonKey];
            $indeks = collect($list)->search(fn($item) => ($item['createdAt'] ?? '') === $key);
            if ($indeks === false && $this->editingKey) {
                throw new \RuntimeException('Entri ini sudah dihapus petugas lain, simpan dibatalkan.');
            }
            foreach ($this->daftarBaris() as $namaDaftar) {
                $tersimpan = $indeks === false ? [] : array_values((array) ($list[$indeks][$namaDaftar] ?? []));
                $entry[$namaDaftar] = $ubahRows && $namaDaftar === $daftar ? $ubahRows($tersimpan) : $tersimpan;
            }
            if ($indeks === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$indeks])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$indeks] = $entry;
            }
            $fresh[$this->jsonKey] = array_values($list);

            $this->updateJsonRI((int) $this->riHdrNo, $fresh);
            $this->muatDariDokumen($fresh);
            foreach ($this->daftarBaris() as $namaDaftar) {
                $this->newForm[$namaDaftar] = $entry[$namaDaftar];
            }

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Surveilans ILO — ' . ($entry['tanggalOperasi'] ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    /** Baris di kolom entri yang belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        return filled($this->barisObat['namaObat'] ?? null)
            || collect($this->barisKultur)->contains(fn($baris) => filled($baris['tgl'] ?? null) || filled($baris['hasil'] ?? null));
    }

    /* ===============================
     | SIMPAN DRAFT / TTD (KUNCI)
     =============================== */
    #[On('simpan-surveilans-ilo-ri')]
    public function saveDraft(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Masih ada baris yang diketik tapi belum tersimpan. Tekan Enter di kolom terakhir, atau kosongkan dengan tombol ×.');
            return;
        }
        if (!$this->adaIsiInti()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal tanggal surveilans / tanggal operasi terlebih dahulu.');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft surveilans tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    public function ttdSaya(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Masih ada baris yang diketik tapi belum tersimpan. Tekan Enter di kolom terakhir, atau kosongkan dengan tombol ×.');
            return;
        }

        $this->validateWithToast();

        $this->newForm['ttd'] = auth()->user()->myuser_name ?? '';
        $this->newForm['ttdCode'] = auth()->user()->myuser_code ?? '';
        $this->newForm['ttdDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Surveilans ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    public function hapusTtd(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['ttd'] = '';
        $this->newForm['ttdCode'] = '';
        $this->newForm['ttdDate'] = '';
    }

    /* ===============================
     | EDIT / LIHAT / BATAL
     =============================== */
    private function hydrateFormFromEntry(array $entri, string $key): void
    {
        $this->newForm = array_replace_recursive($this->defaultForm(), $entri);
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-surveilans-ilo-ri');
    }

    public function editEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        $entri = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entri) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }
        if ($this->entryIsFinal($entri)) {
            $this->dispatch('toast', type: 'error', message: 'Entri sudah terkunci — buka kunci dahulu.');
            return;
        }

        $this->viewOnly = false;
        $this->hydrateFormFromEntry($entri, $key);
        $this->bukaFormulir();
    }

    public function viewEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entri = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entri) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }

        $this->viewOnly = true;
        $this->hydrateFormFromEntry($entri, $key);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri (hanya lihat).');
        $this->bukaFormulir();
    }

    public function cancelEdit(): void
    {
        $this->resetNewForm();
        $this->isiDpjpUtamaBilaKosong();
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-surveilans-ilo-ri');
    }

    /* ===============================
     | BUKA KUNCI / HAPUS
     =============================== */
    public function bukaKunci(string $key): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($key) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $list = $fresh[$this->jsonKey] ?? [];
                $indeks = collect($list)->search(fn($item) => ($item['createdAt'] ?? '') === $key);
                if ($indeks === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $list[$indeks]['finalized'] = false;
                $list[$indeks]['ttd'] = '';
                $list[$indeks]['ttdCode'] = '';
                $list[$indeks]['ttdDate'] = '';
                $fresh[$this->jsonKey] = array_values($list);

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci Surveilans ILO (' . $key . ') oleh ' . (auth()->user()->myuser_name ?? '-'), 'MR');
            });

            $this->incrementVersion('modal-surveilans-ilo-ri');
            $this->dispatch('toast', type: 'success', message: 'Entri dibuka kembali sebagai draft.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal buka kunci: ' . $e->getMessage());
        }
    }

    public function hapus(string $key): void
    {
        if (!auth()->user()?->can('ri.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($key) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $fresh[$this->jsonKey] = collect($fresh[$this->jsonKey] ?? [])
                    ->reject(fn($item) => ($item['createdAt'] ?? '') === $key)
                    ->values()
                    ->toArray();

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Surveilans ILO — ' . $key, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            if ($this->editingKey === $key) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-surveilans-ilo-ri');
            $this->dispatch('toast', type: 'success', message: 'Entri surveilans dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HASIL KULTUR / PEMERIKSAAN (daftar dinamis, pola Leveling Dokter)
     =============================== */
    /** Daftar list hasil yang boleh disentuh aksi di bawah — penjaga argumen dari blade. */
    private array $daftarKultur = ['kulturHasil'];

    private function defaultBarisKultur(): array
    {
        return collect($this->daftarKultur)
            ->mapWithKeys(fn($list) => [$list => ['tgl' => '', 'hasil' => '']])
            ->all();
    }

    private function kulturValid(string $list): bool
    {
        if (!in_array($list, $this->daftarKultur, true)) {
            $this->dispatch('toast', type: 'error', message: 'Daftar hasil tidak dikenal.');
            return false;
        }
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return false;
        }

        return true;
    }

    public function setNowKultur(string $list): void
    {
        if (!$this->kulturValid($list)) {
            return;
        }
        $this->barisKultur[$list]['tgl'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahKultur(string $list): bool
    {
        if (!$this->kulturValid($list)) {
            return false;
        }

        $kolomTgl = "barisKultur.{$list}.tgl";
        $this->validateWithToast(
            [$kolomTgl => ['nullable', 'date_format:d/m/Y H:i:s']],
            [$kolomTgl . '.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.'],
            [$kolomTgl => 'Tanggal'],
        );

        $baris = $this->barisKultur[$list] ?? ['tgl' => '', 'hasil' => ''];
        if (!filled($baris['tgl'] ?? null) && !filled($baris['hasil'] ?? null)) {
            $this->dispatch('toast', type: 'error', message: 'Isi tanggal atau hasil terlebih dahulu.');
            return false;
        }

        $barisBaru = [
            'tgl' => $baris['tgl'] ?? '',
            'hasil' => $baris['hasil'] ?? '',
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            $list,
            fn(array $rows) => [...$rows, $barisBaru],
            'Tambah hasil pemeriksaan',
            'Hasil pemeriksaan tersimpan.',
        );
        if ($tersimpan) {
            $this->barisKultur[$list] = ['tgl' => '', 'hasil' => ''];
        }

        return $tersimpan;
    }

    public function hapusKultur(string $list, int $index): void
    {
        if (!$this->kulturValid($list)) {
            return;
        }
        $this->hapusBaris($list, $index, 'Hapus hasil pemeriksaan', 'Hasil pemeriksaan dihapus.');
    }

    /** Tombol × di kotak isian hasil pemeriksaan. */
    public function batalKultur(string $list): void
    {
        if (!$this->kulturValid($list)) {
            return;
        }
        $this->barisKultur[$list] = ['tgl' => '', 'hasil' => ''];
        $this->resetValidation();
    }

    /* ===============================
     | PEMAKAIAN ANTIBIOTIK (daftar dinamis, pola Leveling Dokter)
     =============================== */
    public function setNowObat(string $field): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->barisObat[$field] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahAntibiotik(): bool
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return false;
        }
        $this->validateWithToast(
            [
                'barisObat.namaObat' => ['required', 'string', 'max:200'],
                'barisObat.tglMulai' => ['nullable', 'date_format:d/m/Y H:i:s'],
                'barisObat.tglSelesai' => ['nullable', 'date_format:d/m/Y H:i:s'],
            ],
            [
                'barisObat.namaObat.required' => ':attribute wajib diisi.',
                'barisObat.namaObat.max' => ':attribute maksimal :max karakter.',
                'barisObat.tglMulai.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
                'barisObat.tglSelesai.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
            ],
            [
                'barisObat.namaObat' => 'Nama Obat',
                'barisObat.tglMulai' => 'Tgl Mulai',
                'barisObat.tglSelesai' => 's/d Tgl',
            ],
        );

        $barisBaru = [
            ...array_replace($this->defaultBarisObat(), $this->barisObat),
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            'antibiotik',
            fn(array $rows) => [...$rows, $barisBaru],
            'Tambah antibiotik ' . $this->barisObat['namaObat'],
            'Antibiotik tersimpan.',
        );
        if ($tersimpan) {
            $this->barisObat = $this->defaultBarisObat();
        }

        return $tersimpan;
    }

    public function hapusAntibiotik(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $this->hapusBaris('antibiotik', $index, 'Hapus antibiotik', 'Antibiotik dihapus.');
    }

    /** Tombol × di kotak isian antibiotik. */
    public function batalAntibiotik(): void
    {
        $this->barisObat = $this->defaultBarisObat();
        $this->resetValidation();
    }

    private function defaultBarisObat(): array
    {
        return ['namaObat' => '', 'tglMulai' => '', 'tglSelesai' => '', 'dosis' => '', 'rute' => '', 'indikasi' => ''];
    }

    /* ===============================
     | SIMPAN PER BARIS (pemasangan, hasil pemeriksaan, antibiotik)
     =============================== */
    /** Semua daftar berbaris di formulir ini — selalu diambil dari DB saat menyimpan. */
    private function daftarBaris(): array
    {
        return [...$this->daftarKultur, 'antibiotik'];
    }

    private function hapusBaris(string $daftar, int $index, string $logVerb, string $pesan): void
    {
        $barisDihapus = $this->newForm[$daftar][$index] ?? null;
        if (!$barisDihapus) {
            return;
        }

        // Dicocokkan lewat ISI baris, bukan nomor urut: petugas lain bisa baru saja mengubah daftarnya.
        $this->simpanPerubahanBaris(
            $daftar,
            function (array $rows) use ($barisDihapus) {
                $posisi = array_search($barisDihapus, $rows);
                if ($posisi !== false) {
                    unset($rows[$posisi]);
                }
                return array_values($rows);
            },
            $logVerb,
            $pesan,
        );
    }

    /** Tambah/hapus baris langsung tersimpan sebagai draft; isian lain di formulir ikut tersimpan. */
    private function simpanPerubahanBaris(string $daftar, callable $ubahRows, string $logVerb, string $pesan): bool
    {
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, $logVerb, $daftar, $ubahRows);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan baris: ' . $e->getMessage());
            return false;
        }

        $this->editingKey = $key;
        $this->dispatch('surveilans-ilo-ri-bersih');
        $this->dispatch('toast', type: 'success', message: $pesan);

        return true;
    }

    /* ===============================
     | CETAK
     =============================== */
    public function cetak(string $key)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entri = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entri) {
            $this->dispatch('toast', type: 'error', message: 'Data surveilans tidak ditemukan.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')
                ->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $pasienData = $this->findDataMasterPasien($this->regNo ?? '');
            $pasien = $pasienData['pasien'] ?? [];

            if (!empty($pasien['tglLahir'])) {
                try {
                    $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])
                        ->diff(Carbon::now(config('app.timezone')))->format('%y Thn, %m Bln %d Hr');
                } catch (\Throwable) {
                    $pasien['thn'] = '-';
                }
            }

            $ttdPath = null;
            if (!empty($entri['ttdCode'])) {
                $ttdImg = DB::table('users')->where('myuser_code', $entri['ttdCode'])->value('myuser_ttd_image');
                if (!empty($ttdImg) && file_exists(TtdUser::pathBerkas($ttdImg))) {
                    $ttdPath = TtdUser::pathBerkas($ttdImg);
                }
            }

            $data = array_merge($pasien, [
                'ttdPath' => $ttdPath,
                'dataRi' => $this->findDataRI($this->riHdrNo) ?: [],
                'form' => array_replace_recursive($this->defaultForm(), $entri),
                'opsiLabel' => SurveilansHaisOptions::labels(),
                'identitasRs' => $identitasRs,
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.surveilans-ilo-ri.cetak-surveilans-ilo-ri-print', ['data' => $data])->setPaper('A4');

            return response()->streamDownload(fn() => print $pdf->output(), 'surveilans-ilo-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

@php
    $opsiFaktorRisiko = \App\Support\Options\SurveilansHaisOptions::FAKTOR_RISIKO;
    $opsiJenisOperasi = \App\Support\Options\SurveilansHaisOptions::JENIS_OPERASI;
    $opsiAsa = \App\Support\Options\SurveilansHaisOptions::ASA_SCORE;
    $opsiParamPemantauan = \App\Support\Options\SurveilansHaisOptions::PARAM_PEMANTAUAN_ILO;
    $opsiRute = \App\Support\Options\SurveilansHaisOptions::RUTE_ANTIBIOTIK;
    $opsiIndikasi = \App\Support\Options\SurveilansHaisOptions::INDIKASI_ANTIBIOTIK;
@endphp

<div>
    {{-- ══ KARTU RINGKAS ══ --}}
    @php $jumlahEntri = count($entriList ?? []); @endphp
    <x-modul-dokumen.kartu judul="Surveilans Infeksi Luka Operasi (ILO)"
        :jumlah="$jumlahEntri"
        satuan="entri"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$riHdrNo || $isFormLocked">
        <x-slot:deskripsi>Pemantauan infeksi daerah operasi — data operasi (jenis, ASA, lama, implan, endoskopi), pemantauan luka hari ke-1 s/d 17 (suhu, drainase, pus, perforasi, fistula), serta kultur. Diisi IPCLN / Perawat ruangan bersama tim kamar operasi.</x-slot:deskripsi>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Tanggal', 'Operasi', 'Dokter yang Merawat', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center w-64']">
                    @forelse (collect($entriList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entri)
                        @php
                            $rowKey = $entri['createdAt'] ?? '';
                            $rowFinal = $this->entryIsFinal($entri);
                        @endphp

                        <tbody wire:key="surv-entri-{{ $rowKey ?: $loop->index }}" x-data="{ open: false }"
                            class="border-b border-hairline dark:border-gray-700">
                            <tr @click="open = !open"
                                class="cursor-pointer align-top hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                <td class="px-2 py-3 text-center align-middle">
                                    <svg class="w-4 h-4 mx-auto text-muted transition-transform" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                    </svg>
                                </td>
                                <td class="px-4 py-3 font-mono text-muted whitespace-nowrap align-middle dark:text-gray-300">
                                    {{ $entri['tanggal'] ?: $rowKey }}
                                </td>
                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                    {{ $entri['tindakanOperasi'] ?: '-' }}
                                    <span class="text-muted-soft">·</span> {{ \App\Support\Options\SurveilansHaisOptions::JENIS_OPERASI[$entri['jenisOperasi'] ?? ''] ?? '-' }}
                                    <div class="text-xs text-muted-soft mt-0.5">Operator: {{ $entri['dokterOperator'] ?: '-' }}</div>
                                </td>
                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                    {{ $entri['dokterMerawat'] ?: '-' }}
                                </td>
                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                    <x-modul-dokumen.status-ttd :nama="$entri['ttd'] ?? ''" />
                                </td>
                                <td class="px-4 py-3 text-center align-middle">
                                    <x-modul-dokumen.status-entri :final="$rowFinal" />
                                </td>
                                <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                    <x-modul-dokumen.aksi-entri jalur="ri" kunci="{{ $rowKey }}" :final="$rowFinal" :terkunci="$isFormLocked"
                                        judulLihat="Lihat entri terkunci"
                                        judulBukaKunci="Buka Kunci Surveilans ILO"
                                        pesanBukaKunci="Buka kunci entri surveilans ini? TTD petugas akan dicabut."
                                        konfirmasiHapus="Yakin hapus entri surveilans ini?" />
                                </td>
                            </tr>

                            {{-- DETAIL (expand) --}}
                            <tr x-show="open" x-cloak>
                                <td colspan="7" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                    <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Diagnosis Akhir</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['diagnosisAkhir'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Faktor Risiko</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ collect((array) ($entri['faktorRisiko'] ?? []))->filter()->keys()->map(fn($kunci) => \App\Support\Options\SurveilansHaisOptions::FAKTOR_RISIKO[$kunci] ?? $kunci)->implode(', ') ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tanggal Operasi</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['tanggalOperasi'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jenis Operasi</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ \App\Support\Options\SurveilansHaisOptions::JENIS_OPERASI[$entri['jenisOperasi'] ?? ''] ?? '-' }}@if (filled($entri['emergensi'] ?? null)) <span class="text-muted">· Emergensi: {{ $entri['emergensi'] }}</span>@endif
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Dokter Operator / Konsultan</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['dokterOperator'] ?: '-' }} <span class="text-muted-soft">/</span> {{ $entri['dokterKonsultan'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Anestesi Umum / Kamar / Ronde</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['anestesiUmum'] ?: '-' }} <span class="text-muted-soft">/</span> {{ $entri['kamarOperasi'] ?: '-' }} <span class="text-muted-soft">/</span> {{ $entri['rondeKe'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Lama Operasi / ASA</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['lamaOperasiJam'] ?: '0' }} jam {{ $entri['lamaOperasiMenit'] ?: '0' }} menit <span class="text-muted-soft">/</span> ASA {{ $entri['asaScore'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Implan / Trauma / Endoskopi / Multipel</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['implan'] ?: '-' }} / {{ $entri['trauma'] ?: '-' }} / {{ $entri['pendekatanEndoskopi'] ?: '-' }} / {{ $entri['prosedurMultipel'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div class="md:col-span-2">
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tanda Infeksi Luka (hari pemantauan)</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                @php
                                                    $hariBertanda = collect((array) ($entri['pemantauan'] ?? []))
                                                        ->map(fn($param, $indeks) => collect((array) $param)->filter()->keys()->map(fn($kunci) => \App\Support\Options\SurveilansHaisOptions::PARAM_PEMANTAUAN_ILO[$kunci] ?? $kunci)->implode(', '))
                                                        ->filter()
                                                        ->map(fn($teks, $indeks) => 'Hari ' . ($indeks + 1) . ': ' . $teks);
                                                @endphp
                                                @forelse ($hariBertanda as $teksHari)
                                                    <div>{{ $teksHari }}</div>
                                                @empty
                                                    -
                                                @endforelse
                                            </dd>
                                        </div>
                                        <div class="md:col-span-2">
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Antibiotik</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                @forelse ((array) ($entri['antibiotik'] ?? []) as $barisAntibiotik)
                                                    @php
                                                        $ringkasAntibiotik = collect([
                                                            $barisAntibiotik['dosis'] ?? null,
                                                            \App\Support\Options\SurveilansHaisOptions::RUTE_ANTIBIOTIK[$barisAntibiotik['rute'] ?? ''] ?? ($barisAntibiotik['rute'] ?? null),
                                                            collect([$barisAntibiotik['tglMulai'] ?? null, $barisAntibiotik['tglSelesai'] ?? null])->filter(fn($bagian) => filled($bagian))->implode(' s/d '),
                                                            \App\Support\Options\SurveilansHaisOptions::INDIKASI_ANTIBIOTIK[$barisAntibiotik['indikasi'] ?? ''] ?? ($barisAntibiotik['indikasi'] ?? null),
                                                        ])->filter(fn($bagian) => filled($bagian))->implode(' · ');
                                                    @endphp
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <span class="font-medium">{{ $barisAntibiotik['namaObat'] ?? '-' }}</span>
                                                        @if ($ringkasAntibiotik)
                                                            <span class="text-muted dark:text-gray-400">{{ $ringkasAntibiotik }}</span>
                                                        @endif
                                                    </div>
                                                @empty
                                                    -
                                                @endforelse
                                            </dd>
                                        </div>
                                        <div class="md:col-span-2">
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Catatan</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                <span class="whitespace-pre-line">{{ $entri['catatan'] ?: '-' }}</span>
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['ttd'] ?: '-' }}
                                                @if (filled($entri['ttdDate']))
                                                    <span class="text-muted">({{ $entri['ttdDate'] }})</span>
                                                @endif
                                            </dd>
                                        </div>
                                    </dl>
                                </td>
                            </tr>
                        </tbody>
                    @empty
                        <x-modul-dokumen.baris-kosong :kolom="7" pesan="Belum ada entri surveilans infeksi luka operasi." />
                    @endforelse
        </x-modul-dokumen.tabel-daftar>

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-surveilans-ilo-ri-{{ $riHdrNo }}" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="rm-surveilans-ilo-ri-{{ $riHdrNo }}" wireKey="rm-surveilans-ilo-ri-{{ $riHdrNo }}-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Surveilans Infeksi Luka Operasi (ILO)', 'saveEvent' => 'simpan-surveilans-ilo-ri']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:surveilans-ilo-ri-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        {{-- Tanpa $editingKey: baris pertama yang tersimpan mengisinya, dan kunci yang berubah menggambar ulang modal. --}}
        <div class="flex flex-col flex-1"
            wire:key="{{ $this->renderKey('modal-surveilans-ilo-ri', [$riHdrNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Surveilans Infeksi Luka Operasi (ILO)"
                ikon="M13 10V3L4 14h7v7l9-11h-7z"
                jalur="RI" :jumlah="count($entriList)" :readOnly="$isFormLocked">
                Formulir Surveilans HAIs — diisi IPCLN / Perawat ruangan.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="surveilans-ilo-display-pasien-{{ $riHdrNo }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="w-full space-y-4">

                    @if ($isFormLocked)
                        <div class="px-4 py-2 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                            Mode tampilan saja (read-only) — pasien sudah pulang / form terkunci.
                        </div>
                    @elseif ($viewOnly)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm border rounded-lg text-blue-800 bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-800 dark:text-blue-300">
                            <span>Menampilkan entri terkunci — hanya lihat.</span>
                            <x-secondary-button type="button" wire:click="cancelEdit" class="px-3 py-1 text-sm"><x-ikon nama="kembali" /> Kembali ke entri baru</x-secondary-button>
                        </div>
                    @elseif ($editingKey)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                            <span>Melanjutkan draft entri <b>{{ $editingKey }}</b>.</span>
                            <x-secondary-button type="button" wire:click="cancelEdit" class="px-3 py-1 text-sm"><x-ikon nama="batal" /> Batal / entri baru</x-secondary-button>
                        </div>
                    @endif

                    {{-- PANEL KRITERIA KASUS (gaya biru-info standar, default tertutup) --}}
                    <div class="overflow-hidden border border-blue-200 rounded-2xl bg-blue-50 dark:bg-blue-900/20 dark:border-blue-700"
                        x-data="{ showKriteria: false }">
                        <button type="button" x-on:click="showKriteria = !showKriteria"
                            class="flex items-center justify-between w-full px-4 py-2.5 text-left transition-colors hover:bg-blue-100 dark:hover:bg-blue-900/30">
                            <span class="flex items-center gap-2 text-base font-semibold text-blue-900 dark:text-blue-200">
                                <svg class="w-4 h-4 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                Kriteria Kasus ILO — Kapan Dihitung Insiden
                            </span>
                            <svg class="w-4 h-4 text-blue-600 transition-transform" :class="showKriteria && 'rotate-180'" fill="none"
                                stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>

                        <div x-show="showKriteria" x-collapse style="display:none" class="px-4 pb-4 space-y-3">
                        <div>
                            <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Definisi:</p>
                            <p class="text-sm text-body dark:text-gray-300">Infeksi pada daerah operasi yang muncul dalam masa pemantauan pasca-operasi — dipantau harian pada lembar ini (hari ke-1 s/d 17).</p>
                        </div>
                        <div class="pt-2 border-t border-blue-200/60 dark:border-blue-700/60">
                            <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Kriteria klinis:</p>
                            <ul class="pl-5 space-y-1 text-sm list-disc text-body dark:text-gray-300">
                                <li>Ditemukan pus / drainase purulen dari luka operasi, perforasi, atau fistula.</li>
                                <li>Dapat disertai demam &ge;38&deg;C dan hasil kultur luka yang positif.</li>
                                <li>Faktor risiko yang ikut dicatat: jenis operasi (bersih s/d kotor), ASA score, lama operasi, implan, prosedur multipel.</li>
                            </ul>
                        </div>
                        <div class="pt-2 border-t border-blue-200/60 dark:border-blue-700/60">
                            <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Cara entri ini dihitung di Laporan Surveilans HAIs:</p>
                            <ul class="pl-5 space-y-1 text-sm list-disc text-body dark:text-gray-300">
                                <li><b>Insiden ILO</b> bila: pada tabel Pemantauan Luka Operasi ada <b>pus, drainase, perforasi, atau fistula</b> dicentang (demam saja belum dihitung insiden).</li>
                                <li>Tiap entri operasi jadi <b>penyebut</b>: ILO per 100 operasi.</li>
                            </ul>
                        </div>
                        <div class="pt-2 border-t border-blue-200/60 dark:border-blue-700/60">
                            <p class="text-sm text-body dark:text-gray-300">
                                <b>Penetapan kasus resmi</b> tetap gabungan <b>gejala klinis + pemeriksaan penunjang + diagnosis DPJP</b>.
                                Isi formulir seapa adanya; angka insiden di laporan manajemen dihitung dari centangan ini dan
                                tetap perlu diverifikasi IPCN sebelum dilaporkan keluar.
                            </p>
                        </div>
                        </div>
                    </div>

                    @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                    <fieldset @disabled($formReadOnly) class="min-w-0 space-y-4">

                        {{-- 1. DATA DASAR --}}
                        <x-border-form title="1. Data Dasar Surveilans" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <x-input-label value="Tanggal / Jam Surveilans *" />
                                    <div class="flex gap-1 mt-1">
                                        <x-text-input wire:model="newForm.tanggal" class="w-full" placeholder="dd/mm/yyyy HH:mm:ss"
                                            :error="$errors->has('newForm.tanggal')" />
                                        <x-now-button wire:click="setNow('tanggal')" :disabled="$formReadOnly" />
                                    </div>
                                    <x-input-error :messages="$errors->get('newForm.tanggal')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Dilakukan Operasi" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.operasi" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['operasi'] ?? null) ? $newForm['operasi'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div class="sm:col-span-2 lg:col-span-4">
                                    <x-input-label value="Diagnosis Akhir" />
                                    <x-text-input wire:model="newForm.diagnosisAkhir" class="w-full mt-1" placeholder="Diagnosis akhir / SMF utama" />
                                </div>
                            </div>
                        </x-border-form>

                        {{-- 2. FAKTOR RISIKO --}}
                        <x-border-form title="2. Faktor Risiko" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach ($opsiFaktorRisiko as $key => $label)
                                    <x-toggle wire:key="fr-{{ $key }}" wire:model="newForm.faktorRisiko.{{ $key }}"
                                        :current="(bool) ($newForm['faktorRisiko'][$key] ?? false)" :disabled="$formReadOnly"
                                        :label="$label" :trueValue="true" :falseValue="false" />
                                @endforeach
                            </div>
                        </x-border-form>

                        {{-- 3. DATA OPERASI --}}
                        <x-border-form title="3. Data Operasi" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <x-input-label value="Tanggal / Jam Operasi *" />
                                    <div class="flex gap-1 mt-1">
                                        <x-text-input wire:model="newForm.tanggalOperasi" class="w-full" placeholder="dd/mm/yyyy HH:mm:ss"
                                            :error="$errors->has('newForm.tanggalOperasi')" />
                                        <x-now-button wire:click="setNow('tanggalOperasi')" :disabled="$formReadOnly" />
                                    </div>
                                    <x-input-error :messages="$errors->get('newForm.tanggalOperasi')" class="mt-1" />
                                </div>
                                <div class="lg:col-span-2">
                                    <x-input-label value="Tindakan Operasi" />
                                    <x-text-input wire:model="newForm.tindakanOperasi" class="w-full mt-1" placeholder="Nama tindakan / prosedur" :error="$errors->has('newForm.tindakanOperasi')" />
                                    <x-input-error :messages="$errors->get('newForm.tindakanOperasi')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Dokter Operator" />
                                    <x-text-input wire:model="newForm.dokterOperator" class="w-full mt-1" placeholder="Nama dokter" />
                                </div>
                                <div>
                                    <x-input-label value="Dokter Konsultan" />
                                    <x-text-input wire:model="newForm.dokterKonsultan" class="w-full mt-1" placeholder="Nama dokter" />
                                </div>
                                <div>
                                    <x-input-label value="Operasi Emergensi" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.emergensi" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['emergensi'] ?? null) ? $newForm['emergensi'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Jenis Operasi" />
                                    <x-select-input wire:model="newForm.jenisOperasi" class="w-full mt-1">
                                        <option value="">—</option>
                                        @foreach ($opsiJenisOperasi as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                                <div>
                                    <x-input-label value="Anestesi Umum" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.anestesiUmum" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['anestesiUmum'] ?? null) ? $newForm['anestesiUmum'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="ASA Score" />
                                    <x-select-input wire:model="newForm.asaScore" class="w-full mt-1">
                                        <option value="">—</option>
                                        @foreach ($opsiAsa as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                                <div>
                                    <x-input-label value="Kamar Operasi" />
                                    <x-text-input wire:model="newForm.kamarOperasi" class="w-full mt-1" placeholder="mis. OK 2" />
                                </div>
                                <div>
                                    <x-input-label value="Ronde Ke" />
                                    <x-text-input wire:model="newForm.rondeKe" class="w-full mt-1" placeholder="mis. 1" />
                                </div>
                                <div>
                                    <x-input-label value="Lama Operasi" />
                                    <div class="flex items-center gap-2 mt-1">
                                        <x-text-input wire:model="newForm.lamaOperasiJam" class="w-full" placeholder="jam" />
                                        <x-text-input wire:model="newForm.lamaOperasiMenit" class="w-full" placeholder="menit" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Implan" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.implan" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['implan'] ?? null) ? $newForm['implan'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Trauma" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.trauma" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['trauma'] ?? null) ? $newForm['trauma'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Pendekatan Endoskopi" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.pendekatanEndoskopi" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['pendekatanEndoskopi'] ?? null) ? $newForm['pendekatanEndoskopi'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Prosedur Multipel" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.prosedurMultipel" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['prosedurMultipel'] ?? null) ? $newForm['prosedurMultipel'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div class="sm:col-span-2 lg:col-span-3">
                                    <x-input-label value="Penanggung Jawab Kamar Operasi" />
                                    <x-text-input wire:model="newForm.penanggungJawabKamarOperasi" class="w-full mt-1" placeholder="Nama penanggung jawab" />
                                </div>
                            </div>
                        </x-border-form>

                        {{-- 4. PEMANTAUAN LUKA OPERASI --}}
                        <x-border-form title="4. Pemantauan Luka Operasi (Hari ke-1 s/d 17)" :collapsible="true" :open="true">
                            <div class="overflow-x-auto">
                                <table class="min-w-full text-sm border-collapse">
                                    <thead>
                                        <tr class="bg-surface-soft dark:bg-gray-800">
                                            <th class="sticky left-0 px-3 py-2 text-left border border-hairline bg-surface-soft dark:bg-gray-800 dark:border-gray-700 text-muted">Parameter</th>
                                            {{-- Ditelusuri dengan key yang sama seperti baris di bawah supaya nomor hari selalu sejajar kolomnya. --}}
                                            @foreach (array_keys($newForm['pemantauan'] ?? []) as $hariKe)
                                                <th class="px-2 py-2 text-center border border-hairline dark:border-gray-700 text-muted">{{ (int) $hariKe + 1 }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($opsiParamPemantauan as $paramPantau => $labelParam)
                                            <tr wire:key="param-{{ $paramPantau }}">
                                                <td class="sticky left-0 px-3 py-2 font-medium border bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700 text-ink dark:text-gray-200 whitespace-nowrap">
                                                    {{ $labelParam }}
                                                </td>
                                                @foreach ($newForm['pemantauan'] ?? [] as $hariKe => $pemantauanHari)
                                                    <td class="px-2 py-2 text-center border border-hairline dark:border-gray-700">
                                                        <x-toggle wire:key="pantau-{{ $hariKe }}-{{ $paramPantau }}"
                                                            wire:model="newForm.pemantauan.{{ $hariKe }}.{{ $paramPantau }}"
                                                            :current="(bool) ($newForm['pemantauan'][$hariKe][$paramPantau] ?? false)"
                                                            :disabled="$formReadOnly" class="justify-center" :trueValue="true" :falseValue="false" />
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <p class="mt-2 text-xs text-muted dark:text-gray-400">
                                Centang parameter yang ditemukan pada hari pemantauan terkait.
                            </p>
                        </x-border-form>

                        {{-- 5. KULTUR --}}
                        <x-border-form title="5. Hasil Kultur" :collapsible="true" :open="true">
                            <div class="space-y-3">
                                {{-- Tak ada lagi toggle "Dilakukan": ada-tidaknya baris hasil di bawah sudah menjawabnya. --}}
                                <x-surveilans.kultur-list namaDaftar="kulturHasil" title="Hasil Kultur"
                                    :barisList="$newForm['kulturHasil'] ?? []" :barisBaru="$barisKultur['kulturHasil'] ?? []"
                                    :formReadOnly="$formReadOnly" hasilLabel="Hasil" hasilPlaceholder="Hasil kultur"
                                    kosongTeks="Belum ada hasil kultur." />
                            </div>
                        </x-border-form>

                        {{-- 6. PEMAKAIAN ANTIBIOTIK --}}
                        <x-border-form title="6. Pemakaian Antibiotik" :collapsible="true" :open="true">
                            {{-- Tak ada toggle "Ada Pemakaian Antibiotik": daftar di bawah sudah menjawabnya. --}}
                            <div>
                                <x-surveilans.antibiotik-list :barisList="$newForm['antibiotik'] ?? []" :barisBaru="$barisObat"
                                    :formReadOnly="$formReadOnly" :opsiRute="$opsiRute" :opsiIndikasi="$opsiIndikasi" />
                            </div>
                        </x-border-form>

                        {{-- 7. PENUTUP & TTD --}}
                        <x-border-form title="7. Catatan & Tanda Tangan" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                                <div class="space-y-3">
                                    <div>
                                        <x-input-label value="Mengetahui — Dokter yang Merawat" />
                                        {{-- Terisi otomatis dari DPJP Utama (Leveling Dokter, Pengkajian Awal RI),
                                             tetap bisa diganti — penanda tangan tak selalu DPJP Utama. --}}
                                        <div class="mt-1">
                                            <x-ppa-combobox wireModel="newForm.dokterMerawat" :disabled="$formReadOnly"
                                                placeholder="Nama dokter — pilih dari daftar atau ketik" />
                                        </div>
                                    </div>
                                    <div>
                                        <x-input-label value="Catatan" />
                                        <x-textarea wire:model="newForm.catatan" rows="3" class="w-full mt-1" placeholder="Catatan tambahan surveilans" :error="$errors->has('newForm.catatan')" />
                                        <x-input-error :messages="$errors->get('newForm.catatan')" class="mt-1" />
                                    </div>
                                </div>
                                <div class="space-y-2">
                                    <x-signature.ttd-petugas :framed="false" :allowClear="false"
                                        :ttd="$newForm['ttd'] ?? ''" :date="$newForm['ttdDate'] ?? ''"
                                        :code="$newForm['ttdCode'] ?? ''" :locked="$formReadOnly"
                                        sign="ttdSaya" nameLabel="Perawat / IPCLN" dateLabel="Jam TTD" signLabel="TTD & Kunci" />
                                    <p class="text-xs text-muted dark:text-gray-400">
                                        TTD petugas = memvalidasi &amp; <strong>mengunci</strong> entri surveilans ini.
                                        Kolom wajib yang belum terisi akan ditandai merah lebih dulu.
                                    </p>
                                </div>
                            </div>
                        </x-border-form>

                    </fieldset>

                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :lihat="$viewOnly || $isFormLocked" :mengedit="$editingKey">
            </x-modul-dokumen.footer>

        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

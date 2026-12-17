<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/surveilans-plebitis-ri/rm-surveilans-plebitis-ri-actions.blade.php
// Surveilans HAIs — IADP & Plebitis (Formulir Surveilans HIPPII F/011/001/R/03).
// Multi-entri: Draft → TTD (kunci) → Lihat/Cetak → Buka Kunci/Hapus. Disimpan di datadaftarri_json.
// Peta opsi tunggal ada di App\Support\Options\SurveilansHaisOptions (dipakai form, cetak & viewer RM).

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
    protected array $renderAreas = ['modal-surveilans-plebitis-ri'];

    /** Key penyimpanan di datadaftarri_json */
    private string $jsonKey = 'surveilansPlebitisRI';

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

    /** Baris staging "Pemasangan" sebelum masuk daftar (pola Leveling Dokter: form tambah + tabel). */
    public array $barisPasang = [];

    /** createdAt entri yang sedang diedit; null = entri baru. */
    public ?string $editingKey = null;

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    /** true = entri terkunci ditampilkan read-only di formulir. */
    public bool $viewOnly = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->entriList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }

    /* ===============================
     | DEFAULT FORM
     =============================== */
    public function defaultForm(): array
    {
        $tandaKosong = array_fill_keys(
            array_merge(
                array_keys(SurveilansHaisOptions::TANDA_IADP_BALITA),
                array_keys(SurveilansHaisOptions::TANDA_IADP_DEWASA),
            ),
            false,
        );

        return [
            // ── Data dasar surveilans ──
            'tanggal' => '',
            'diagnosisAkhir' => '',
            'faktorRisiko' => array_fill_keys(array_keys(SurveilansHaisOptions::FAKTOR_RISIKO), false),

            // ── IADP & Plebitis ──
            'kateterPerifer' => '',
            'kateterVCentral' => '',
            'kateterUmbilikal' => '',
            'kelompokUsia' => '',
            'pemasangan' => [],
            'tujuanPemasangan' => array_fill_keys(array_keys(SurveilansHaisOptions::TUJUAN_PEMASANGAN), false),
            'tujuanKeterangan' => '',
            'kulturDarahHasil' => [],
            'kulturPusHasil' => [],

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

    /**
     * Lengkapi entri tersimpan dengan key yang belum ada saat record itu dibuat
     * (mis. `jenisAkses` per baris pemasangan) — normalisasi di loader, bukan
     * ditambal null-coalesce di blade.
     */
    private function normalisasiEntri(array $entri): array
    {
        $entri = array_replace_recursive($this->defaultForm(), $entri);

        $entri['pemasangan'] = array_map(
            fn($baris) => array_replace_recursive($this->defaultBarisPasang(), is_array($baris) ? $baris : []),
            $entri['pemasangan'] ?? [],
        );

        return $entri;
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
        $this->barisPasang = $this->defaultBarisPasang();
        $this->registerAreas(['modal-surveilans-plebitis-ri']);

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
        $this->dispatch('open-modal', name: "rm-surveilans-plebitis-ri-{$this->riHdrNo}");
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('surveilans-plebitis-ri-bersih');
        $this->dispatch('close-modal', name: "rm-surveilans-plebitis-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | VALIDASI (minimal)
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.tanggal' => 'required|date_format:d/m/Y H:i:s',
            'newForm.kelompokUsia' => 'required|string',
            'newForm.diagnosisAkhir' => 'nullable|string|max:500',
            'newForm.catatan' => 'nullable|string|max:2000',
        ];
    }

    protected function messages(): array
    {
        return [
            'newForm.tanggal.required' => ':attribute wajib diisi.',
            'newForm.tanggal.date_format' => 'Format :attribute harus dd/mm/yyyy HH:mm:ss.',
            'newForm.kelompokUsia.required' => ':attribute wajib diisi.',
            'newForm.diagnosisAkhir.max' => ':attribute maksimal :max karakter.',
            'newForm.catatan.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.tanggal' => 'Tanggal/jam surveilans',
            'newForm.kelompokUsia' => 'Kelompok usia pasien',
            'newForm.diagnosisAkhir' => 'Diagnosis akhir',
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
        $this->barisPasang = $this->defaultBarisPasang();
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

    /** Isi field tanggal (boleh nested, mis. "pemasangan.0.tglMulai") dengan waktu sekarang. */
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

    /** Minimal ada tanggal atau salah satu isian inti sebelum boleh disimpan. */
    private function adaIsiInti(): bool
    {
        if (filled($this->newForm['tanggal'] ?? null) || filled($this->newForm['kelompokUsia'] ?? null)) {
            return true;
        }

        return collect($this->newForm['pemasangan'] ?? [])->contains(fn($row) => filled($row['lokasi'] ?? null));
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

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Surveilans IADP & Plebitis — ' . ($entry['tanggal'] ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    /** Baris di kolom entri yang belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        return filled($this->barisObat['namaObat'] ?? null)
            || collect($this->barisKultur)->contains(fn($baris) => filled($baris['tgl'] ?? null) || filled($baris['hasil'] ?? null))
            || filled($this->barisPasang['lokasi'] ?? null) || filled($this->barisPasang['tglMulai'] ?? null);
    }

    /* ===============================
     | SIMPAN DRAFT / TTD (KUNCI)
     =============================== */
    #[On('simpan-surveilans-plebitis-ri')]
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
            $this->dispatch('toast', type: 'error', message: 'Isi minimal tanggal / kelompok usia / lokasi pemasangan terlebih dahulu.');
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

    /** TTD petugas = aksi terakhir sekaligus mengunci entri. */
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
        $this->newForm = $this->normalisasiEntri($entri);
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-surveilans-plebitis-ri');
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
        $this->incrementVersion('modal-surveilans-plebitis-ri');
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

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci Surveilans IADP & Plebitis (' . $key . ') oleh ' . (auth()->user()->myuser_name ?? '-'), 'MR');
            });

            $this->incrementVersion('modal-surveilans-plebitis-ri');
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

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Surveilans IADP & Plebitis — ' . $key, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            if ($this->editingKey === $key) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-surveilans-plebitis-ri');
            $this->dispatch('toast', type: 'success', message: 'Entri surveilans dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | PEMASANGAN (daftar dinamis, pola Leveling Dokter)
     =============================== */
    /** Bentuk kosong baris pemasangan — kunci tanda infeksi gabungan kedua kelompok usia. */
    private function defaultBarisPasang(): array
    {
        return [
            // Penentu penyebut di Laporan Surveilans HAIs: sentral/umbilikal → hari CVL
            // (basis IAD), perifer → hari IV line (basis plebitis).
            'jenisAkses' => '',
            'lokasi' => '',
            'tglMulai' => '',
            'tglSelesai' => '',
            'hariKe' => '',
            'tanda' => array_fill_keys(
                array_merge(
                    array_keys(SurveilansHaisOptions::TANDA_IADP_BALITA),
                    array_keys(SurveilansHaisOptions::TANDA_IADP_DEWASA),
                ),
                false,
            ),
        ];
    }

    /** Set tanggal/jam sekarang pada baris pemasangan yang sedang disusun. */
    public function setNowPasang(string $field): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->barisPasang[$field] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahPemasangan(): bool
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return false;
        }
        // Jenis akses wajib: penentu baris ini masuk penyebut IAD (hari CVL) atau plebitis (hari IV line).
        $this->validateWithToast(
            [
                'barisPasang.jenisAkses' => ['required'],
                'barisPasang.tglMulai' => ['nullable', 'date_format:d/m/Y H:i:s'],
                'barisPasang.tglSelesai' => ['nullable', 'date_format:d/m/Y H:i:s'],
            ],
            [
                'barisPasang.jenisAkses.required' => ':attribute wajib dipilih.',
                'barisPasang.tglMulai.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
                'barisPasang.tglSelesai.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
            ],
            [
                'barisPasang.jenisAkses' => 'Jenis Akses',
                'barisPasang.tglMulai' => 'Tgl Pasang',
                'barisPasang.tglSelesai' => 's/d Tgl Lepas',
            ],
        );
        if (!filled($this->barisPasang['lokasi'] ?? null) && !filled($this->barisPasang['tglMulai'] ?? null)) {
            $this->dispatch('toast', type: 'error', message: 'Isi lokasi pemasangan terlebih dahulu.');
            return false;
        }

        $barisBaru = [
            ...array_replace($this->defaultBarisPasang(), $this->barisPasang),
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            'pemasangan',
            fn(array $rows) => [...$rows, $barisBaru],
            'Tambah pemasangan ' . ($this->barisPasang['lokasi'] ?: '-'),
            'Baris pemasangan tersimpan.',
        );
        if ($tersimpan) {
            $this->barisPasang = $this->defaultBarisPasang();
        }

        return $tersimpan;
    }

    public function hapusPemasangan(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $this->hapusBaris('pemasangan', $index, 'Hapus pemasangan', 'Baris pemasangan dihapus.');
    }

    /** Tombol × di kotak isian pemasangan. */
    public function batalPemasangan(): void
    {
        $this->barisPasang = $this->defaultBarisPasang();
        $this->resetValidation();
    }

    /* ===============================
     | HASIL KULTUR / PEMERIKSAAN (daftar dinamis, pola Leveling Dokter)
     =============================== */
    /** Daftar list hasil yang boleh disentuh aksi di bawah — penjaga argumen dari blade. */
    private array $daftarKultur = ['kulturDarahHasil', 'kulturPusHasil'];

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
        return [...$this->daftarKultur, 'antibiotik', 'pemasangan'];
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
        $this->dispatch('surveilans-plebitis-ri-bersih');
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
                'form' => $this->normalisasiEntri($entri),
                'opsiLabel' => SurveilansHaisOptions::labels(),
                'identitasRs' => $identitasRs,
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.surveilans-plebitis-ri.cetak-surveilans-plebitis-ri-print', ['data' => $data])->setPaper('A4');

            return response()->streamDownload(fn() => print $pdf->output(), 'surveilans-plebitis-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

@php
    $opsiFaktorRisiko = \App\Support\Options\SurveilansHaisOptions::FAKTOR_RISIKO;
    $opsiKelompokUsia = \App\Support\Options\SurveilansHaisOptions::KELOMPOK_USIA;
    $opsiJenisAkses = \App\Support\Options\SurveilansHaisOptions::JENIS_AKSES;
    $opsiTandaBalita = \App\Support\Options\SurveilansHaisOptions::TANDA_IADP_BALITA;
    $opsiTandaDewasa = \App\Support\Options\SurveilansHaisOptions::TANDA_IADP_DEWASA;
    $opsiTujuan = \App\Support\Options\SurveilansHaisOptions::TUJUAN_PEMASANGAN;
    $opsiRute = \App\Support\Options\SurveilansHaisOptions::RUTE_ANTIBIOTIK;
    $opsiIndikasi = \App\Support\Options\SurveilansHaisOptions::INDIKASI_ANTIBIOTIK;
@endphp

<div>
    {{-- ══ KARTU RINGKAS ══ --}}
    @php $jumlahEntri = count($entriList ?? []); @endphp
    <x-modul-dokumen.kartu judul="Surveilans Infeksi Aliran Darah Primer & Plebitis"
        :jumlah="$jumlahEntri"
        satuan="entri"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$riHdrNo || $isFormLocked">
        <x-slot:deskripsi>Pemantauan infeksi aliran darah primer (IADP) &amp; plebitis pada pemasangan kateter perifer / vena sentral / umbilikal — lokasi &amp; lama pemasangan, tanda infeksi per kelompok usia, tujuan pemasangan, serta hasil kultur darah &amp; pus. Diisi IPCLN / Perawat ruangan.</x-slot:deskripsi>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Tanggal', 'Akses Vaskular', 'Dokter yang Merawat', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center w-64']">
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
                                    {{ \App\Support\Options\SurveilansHaisOptions::KELOMPOK_USIA[$entri['kelompokUsia'] ?? ''] ?? '-' }}
                                    <span class="text-muted-soft">·</span> Lokasi: {{ collect($entri['pemasangan'] ?? [])->pluck('lokasi')->filter()->implode(', ') ?: '-' }}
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
                                        judulBukaKunci="Buka Kunci Surveilans IADP &amp; Plebitis"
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
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Kateter Perifer / Sentral / Umbilikal</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ $entri['kateterPerifer'] ?: '-' }} / {{ $entri['kateterVCentral'] ?: '-' }} / {{ $entri['kateterUmbilikal'] ?: '-' }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Kelompok Usia</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ \App\Support\Options\SurveilansHaisOptions::KELOMPOK_USIA[$entri['kelompokUsia'] ?? ''] ?? '-' }}
                                            </dd>
                                        </div>
                                        <div class="md:col-span-2">
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tujuan Pemasangan</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                {{ collect((array) ($entri['tujuanPemasangan'] ?? []))->filter()->keys()->map(fn($kunci) => \App\Support\Options\SurveilansHaisOptions::TUJUAN_PEMASANGAN[$kunci] ?? $kunci)->implode(', ') ?: '-' }}@if (filled($entri['tujuanKeterangan'] ?? null)) <span class="text-muted">({{ $entri['tujuanKeterangan'] }})</span>@endif
                                            </dd>
                                        </div>
                                        <div class="md:col-span-2">
                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Riwayat Pemasangan</dt>
                                            <dd class="mt-0.5 text-ink dark:text-gray-200">
                                                @forelse ((array) ($entri['pemasangan'] ?? []) as $barisPasang)
                                                    @php
                                                        $tandaPasang = collect((array) ($barisPasang['tanda'] ?? []))->filter()->keys()
                                                            ->map(fn($kunci) => (\App\Support\Options\SurveilansHaisOptions::TANDA_IADP_BALITA + \App\Support\Options\SurveilansHaisOptions::TANDA_IADP_DEWASA)[$kunci] ?? $kunci)->implode(', ');
                                                        $rentangPasang = collect([$barisPasang['tglMulai'] ?? null, $barisPasang['tglSelesai'] ?? null])->filter(fn($bagian) => filled($bagian))->implode(' s/d ');
                                                    @endphp
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <span class="font-medium">{{ \App\Support\Options\SurveilansHaisOptions::JENIS_AKSES[$barisPasang['jenisAkses'] ?? ''] ?? (($barisPasang['jenisAkses'] ?? '') ?: '-') }}@if (filled($barisPasang['lokasi'] ?? null)) <span class="text-muted">· {{ $barisPasang['lokasi'] }}</span>@endif</span>
                                                        @if ($rentangPasang)
                                                            <span class="text-muted dark:text-gray-400">{{ $rentangPasang }}</span>
                                                        @endif
                                                        @if (filled($barisPasang['hariKe'] ?? null))
                                                            <span class="text-muted dark:text-gray-400">hari ke-{{ $barisPasang['hariKe'] }}</span>
                                                        @endif
                                                        @if ($tandaPasang)
                                                            <x-badge variant="danger">{{ $tandaPasang }}</x-badge>
                                                        @endif
                                                    </div>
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
                        <x-modul-dokumen.baris-kosong :kolom="7" pesan="Belum ada entri surveilans IADP &amp; plebitis." />
                    @endforelse
        </x-modul-dokumen.tabel-daftar>

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-surveilans-plebitis-ri-{{ $riHdrNo }}" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="rm-surveilans-plebitis-ri-{{ $riHdrNo }}" wireKey="rm-surveilans-plebitis-ri-{{ $riHdrNo }}-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Surveilans Infeksi Aliran Darah Primer & Plebitis', 'saveEvent' => 'simpan-surveilans-plebitis-ri']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:surveilans-plebitis-ri-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        {{-- Tanpa $editingKey: baris pertama yang tersimpan mengisinya, dan kunci yang berubah menggambar ulang modal. --}}
        <div class="flex flex-col flex-1"
            wire:key="{{ $this->renderKey('modal-surveilans-plebitis-ri', [$riHdrNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Surveilans Infeksi Aliran Darah Primer & Plebitis"
                ikon="M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z"
                jalur="RI" :jumlah="count($entriList)" :readOnly="$isFormLocked">
                Formulir Surveilans HAIs — diisi IPCLN / Perawat ruangan.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="surveilans-plebitis-display-pasien-{{ $riHdrNo }}" />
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
                                Kriteria Kasus IAD &amp; Plebitis — Kapan Dihitung Insiden
                            </span>
                            <svg class="w-4 h-4 text-blue-600 transition-transform" :class="showKriteria && 'rotate-180'" fill="none"
                                stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>

                        <div x-show="showKriteria" x-collapse style="display:none" class="px-4 pb-4 space-y-3">
                        <div>
                            <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Definisi (HIPPII / Pedoman Surveilans PPI Kemenkes 2011):</p>
                            <ul class="pl-5 space-y-1 text-sm list-disc text-body dark:text-gray-300">
                                <li><b>IAD</b> = infeksi aliran darah akibat pemasangan <i>Central Line</i> / kateter umbilikal yang terjadi setelah alat terpasang <b>&gt; 2 hari kalender</b>.</li>
                                <li><b>Plebitis</b> = inflamasi vena akibat trauma mekanik (jarum/kateter), trauma kimia (cairan infus), atau kontaminasi bakteri.</li>
                            </ul>
                        </div>
                        <div class="pt-2 border-t border-blue-200/60 dark:border-blue-700/60">
                            <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Kriteria klinis:</p>
                            <ul class="pl-5 space-y-1 text-sm list-disc text-body dark:text-gray-300">
                                <li><b>IAD</b> — ada patogen dari &ge;1 kultur darah <b>dan</b> minimal 1 tanda: pasien &gt;1 th (demam &gt;38&deg;C, menggigil, hipotensi); pasien &le;1 th (demam &gt;38&deg;C, hipotermi &lt;36&deg;C, apnoe/bradikardia).</li>
                                <li><b>Plebitis</b> — bengkak, kemerahan, panas, dan nyeri pada area sekitar insersi kateter intravena.</li>
                            </ul>
                        </div>
                        <div class="pt-2 border-t border-blue-200/60 dark:border-blue-700/60">
                            <p class="mb-1.5 text-sm font-semibold text-ink dark:text-gray-200">Cara entri ini dihitung di Laporan Surveilans HAIs:</p>
                            <ul class="pl-5 space-y-1 text-sm list-disc text-body dark:text-gray-300">
                                <li>Yang dipakai adalah <b>Jenis Akses per baris pemasangan</b> (bukan toggle di atas): baris <b>sentral/umbilikal</b> masuk hitungan IAD &amp; hari CVL, baris <b>perifer</b> masuk hitungan plebitis &amp; hari IV line. Satu entri boleh memuat keduanya.</li>
                                <li><b>Insiden IAD</b> bila: ada baris akses <b>sentral/umbilikal</b> yang terpasang <b>&ge; 3 hari kalender</b> (hari pasang = hari ke-1) + ada tanda sistemik dicentang (suhu &gt;38&deg;C, suhu &lt;37&deg;C, menggigil, sistolik &lt;90, apnu, nadi &gt;100) + <b>ada minimal satu baris Hasil Kultur Darah</b> terisi.</li>
                                <li><b>Insiden Plebitis</b> bila: ada baris akses <b>perifer</b> dengan tanda lokal dicentang (nyeri, merah, kalor, pus, bengkak) — tanpa syarat lama pemasangan.</li>
                                <li>Tanggal pasang/lepas di sini dipakai untuk <b>syarat &ge;3 hari</b> dan menentukan bulan kasus. <b>Penyebutnya</b> (hari CVL &amp; hari IV line) diambil dari <b>Observasi &rarr; Alat Invasif</b>, yang diisi perawat ruangan untuk semua pasien terpasang alat — pastikan entri di sana juga ada.</li>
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
                                    <x-input-label value="Kelompok Usia *" />
                                    <x-select-input wire:model.live="newForm.kelompokUsia" class="w-full mt-1"
                                        :error="$errors->has('newForm.kelompokUsia')">
                                        <option value="">—</option>
                                        @foreach ($opsiKelompokUsia as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('newForm.kelompokUsia')" class="mt-1" />
                                </div>
                                <div class="sm:col-span-2 lg:col-span-4">
                                    <x-input-label value="Diagnosis Akhir" />
                                    <x-text-input wire:model="newForm.diagnosisAkhir" class="w-full mt-1" placeholder="Diagnosis akhir / SMF utama" :error="$errors->has('newForm.diagnosisAkhir')" />
                                    <x-input-error :messages="$errors->get('newForm.diagnosisAkhir')" class="mt-1" />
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

                        {{-- 3. PEMASANGAN KATETER --}}
                        <x-border-form title="3. Pemasangan Kateter" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <x-input-label value="Kateter Perifer" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.kateterPerifer" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['kateterPerifer'] ?? null) ? $newForm['kateterPerifer'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Kateter Vena Central" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.kateterVCentral" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['kateterVCentral'] ?? null) ? $newForm['kateterVCentral'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Kateter Umbilikal" />
                                    <div class="mt-2">
                                        <x-toggle wire:model="newForm.kateterUmbilikal" trueValue="Ya" falseValue="Tidak"
                                            :label="filled($newForm['kateterUmbilikal'] ?? null) ? $newForm['kateterUmbilikal'] : 'Belum diisi'" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                            </div>

                            @php
                                $usia = $newForm['kelompokUsia'] ?? '';
                                $opsiTanda = $usia === 'balita' ? $opsiTandaBalita : ($usia === 'dewasa' ? $opsiTandaDewasa : []);
                            @endphp

                            <div class="mt-4">
                                <p class="mb-2 text-xs font-semibold tracking-wide uppercase text-muted-soft">
                                    Lokasi Pemasangan &amp; Tanda Infeksi
                                    @if ($usia)
                                        — {{ $opsiKelompokUsia[$usia] ?? '' }}
                                    @endif
                                </p>

                                @if (!$usia)
                                    <p class="px-3 py-2 text-sm border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                                        Pilih <b>Kelompok Usia</b> pada bagian 1 agar daftar tanda infeksi yang sesuai muncul.
                                    </p>
                                @endif

                                @unless ($formReadOnly)
                                    <x-modul-dokumen.kotak-entri simpan="tambahPemasangan" batal="batalPemasangan" wire:key="pemasangan-entri" class="mb-3 sm:grid-cols-2 min-[1360px]:grid-cols-[13rem_minmax(0,1fr)_16rem_16rem_5rem_auto]">
                                        <div>
                                            <x-input-label value="Jenis Akses" required class="whitespace-nowrap" />
                                            <x-select-input wire:model="barisPasang.jenisAkses" :error="$errors->has('barisPasang.jenisAkses')" class="mt-1 !pl-2 !pr-8">
                                                <option value="">— pilih —</option>
                                                @foreach ($opsiJenisAkses as $key => $label)
                                                    <option value="{{ $key }}">{{ $label }}</option>
                                                @endforeach
                                            </x-select-input>
                                            <x-input-error :messages="$errors->get('barisPasang.jenisAkses')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="Lokasi" class="whitespace-nowrap" />
                                            <x-text-input wire:model="barisPasang.lokasi" class="w-full mt-1 !px-2" placeholder="mis. vena metacarpal dextra" />
                                        </div>
                                        <div>
                                            <x-input-label value="Tgl Pasang" class="whitespace-nowrap" />
                                            <div class="flex gap-1 mt-1">
                                                <x-text-input wire:model="barisPasang.tglMulai" x-on:keydown.enter="if (!$el.value.trim()) $wire.setNowPasang('tglMulai')" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('barisPasang.tglMulai')" class="w-full !px-2" />
                                                <x-now-button wire:click="setNowPasang('tglMulai')" x-on:click="fokus(3)" class="!p-2 shrink-0" />
                                            </div>
                                            <x-input-error :messages="$errors->get('barisPasang.tglMulai')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="s/d Tgl Lepas" class="whitespace-nowrap" />
                                            <div class="flex gap-1 mt-1">
                                                <x-text-input wire:model="barisPasang.tglSelesai" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('barisPasang.tglSelesai')" class="w-full !px-2" />
                                                <x-now-button wire:click="setNowPasang('tglSelesai')" x-on:click="fokus(4)" class="!p-2 shrink-0" />
                                            </div>
                                            <x-input-error :messages="$errors->get('barisPasang.tglSelesai')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="Hari Ke" class="whitespace-nowrap" />
                                            <x-text-input wire:model="barisPasang.hariKe" class="w-full mt-1 !px-2" placeholder="3" />
                                        </div>
                                        <x-slot:petunjuk>
                                            <strong>Enter</strong> = pindah kolom (di Tgl Pasang yang kosong: isi waktu sekarang). Di tanda infeksi: <strong>Spasi</strong> = nyala / mati, <strong>Tab</strong> = tanda berikutnya. <strong>Enter</strong> di kolom terakhir = langsung tersimpan beserta nama petugasnya.
                                        </x-slot:petunjuk>
                                        @if ($opsiTanda)
                                            <x-slot:lanjutan class="grid grid-cols-2 gap-2 pt-3 border-t sm:grid-cols-3 lg:grid-cols-5 border-hairline dark:border-gray-700">
                                                @foreach ($opsiTanda as $key => $label)
                                                    <x-toggle-alpine wire:key="tanda-baru-{{ $key }}" wire:model="barisPasang.tanda.{{ $key }}" :label="$label" />
                                                @endforeach
                                            </x-slot:lanjutan>
                                        @endif
                                    </x-modul-dokumen.kotak-entri>
                                @endunless

                                <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                                    <table class="ds-table ds-table-entri">
                                        <thead>
                                            <tr>
                                                <th class="ds-c w-10">No</th>
                                                <th>Lokasi &amp; Petugas</th>
                                                <th>Waktu</th>
                                                <th>Tanda Infeksi</th>
                                                <th class="ds-c w-24">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse ($newForm['pemasangan'] ?? [] as $indeks => $baris)
                                                @php
                                                    $tandaBaris = collect($opsiTanda ?: ($opsiTandaBalita + $opsiTandaDewasa))
                                                        ->filter(fn($lbl, $k) => !empty($baris['tanda'][$k]))
                                                        ->values()
                                                        ->implode(', ');
                                                @endphp
                                                <tr wire:key="pasang-{{ $indeks }}">
                                                    <td class="ds-c ds-td-meta">{{ $indeks + 1 }}</td>
                                                    <td>
                                                        <div class="ds-td-strong !text-base">{{ ($baris['lokasi'] ?? '') ?: '-' }}</div>
                                                        <div class="text-muted dark:text-gray-400">{{ $opsiJenisAkses[$baris['jenisAkses'] ?? ''] ?? '-' }}</div>
                                                        <div class="ds-td-meta !text-sm">{{ ($baris['petugas'] ?? '') ?: '-' }}</div>
                                                    </td>
                                                    <td>
                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                            'Pasang' => $baris['tglMulai'] ?? '',
                                                            'Lepas' => $baris['tglSelesai'] ?? '',
                                                            'Hari ke' => $baris['hariKe'] ?? '',
                                                        ]" />
                                                    </td>
                                                    <td class="!text-base">{{ $tandaBaris ?: '-' }}</td>
                                                    <td class="ds-c">
                                                        @if (!$formReadOnly)
                                                            <x-hapus-button :action="'hapusPemasangan(' . $indeks . ')'" title="Hapus Baris" message="Yakin hapus baris pemasangan ini? Baris langsung terhapus dari formulir tersimpan." />
                                                        @else
                                                            <span class="text-muted-soft">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="5" class="ds-c italic text-muted-soft">Belum ada baris pemasangan.</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </x-border-form>

                        {{-- 4. TUJUAN PEMASANGAN --}}
                        <x-border-form title="4. Tujuan Pemasangan" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                @foreach ($opsiTujuan as $key => $label)
                                    <x-toggle wire:key="tujuan-{{ $key }}" wire:model="newForm.tujuanPemasangan.{{ $key }}"
                                        :current="(bool) ($newForm['tujuanPemasangan'][$key] ?? false)" :disabled="$formReadOnly"
                                        :label="$label" :trueValue="true" :falseValue="false" />
                                @endforeach
                            </div>
                            <div class="mt-3">
                                <x-input-label value="Keterangan (jenis cairan / obat spesifik)" />
                                <x-textarea wire:model="newForm.tujuanKeterangan" rows="2" class="w-full mt-1"
                                    placeholder="mis. RL 20 tpm, ceftriaxone 2x1 gr" />
                            </div>
                        </x-border-form>

                        {{-- 5. KULTUR --}}
                        <x-border-form title="5. Hasil Kultur" :collapsible="true" :open="true">
                            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                                <div class="space-y-3">
                                    {{-- Tak ada lagi toggle "Dilakukan": ada-tidaknya baris hasil di bawah
                                         sudah menjawabnya, dan itu pula yang dibaca aturan kasus IAD. --}}
                                    <x-surveilans.kultur-list namaDaftar="kulturDarahHasil" title="Hasil Kultur Darah"
                                        :barisList="$newForm['kulturDarahHasil'] ?? []" :barisBaru="$barisKultur['kulturDarahHasil'] ?? []"
                                        :formReadOnly="$formReadOnly" hasilLabel="Hasil" hasilPlaceholder="Hasil kultur darah"
                                        kosongTeks="Belum ada hasil kultur darah." />
                                </div>
                                <div class="space-y-3">
                                    <x-surveilans.kultur-list namaDaftar="kulturPusHasil" title="Hasil Kultur Pus"
                                        :barisList="$newForm['kulturPusHasil'] ?? []" :barisBaru="$barisKultur['kulturPusHasil'] ?? []"
                                        :formReadOnly="$formReadOnly" hasilLabel="Hasil" hasilPlaceholder="Hasil kultur pus"
                                        kosongTeks="Belum ada hasil kultur pus." />
                                </div>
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

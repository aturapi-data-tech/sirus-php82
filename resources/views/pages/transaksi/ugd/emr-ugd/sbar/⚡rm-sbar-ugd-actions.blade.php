<?php
// resources/views/pages/transaksi/ugd/emr-ugd/sbar/rm-sbar-ugd-actions.blade.php
// Format menyalin SBAR Rawat Inap (sbar-ri/rm-sbar-ri-actions). Perbedaan yang disengaja:
//  - Sumber data: datadaftarugd_json (rjNo) via EmrUGDTrait, node root `sbar`.
//  - DPJP = dokter kunjungan UGD (drId/drDesc), bukan leveling Pengkajian Awal RI.
//  - Simpan pakai tombol milik komponen (Tambah/Perbarui SBAR) — footer Simpan EMR UGD
//    hanya menyimpan SOAP, tidak tab-aware seperti EMR RI.

use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /**
     * IRISAN dokumen: hanya cabang `sbar`.
     *
     * Dokumen `datadaftarugd_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam withUgdLock().
     */
    public array $daftarSbar = [];

    /** Skalar identitas yang ikut dipakai komponen ini (dulu dibaca dari dokumen penuh). */
    public ?string $regNoPasien = null;
    public string $dpjpId = '';
    public string $dpjpDesc = '';

    public string $activeProfession = 'Semua';
    public array $professionTabs = ['Semua', 'Dokter', 'Perawat', 'Apoteker', 'Gizi', 'Penunjang'];

    public array $formEntrySBAR = [
        'tglSBAR' => '',
        'petugasSBAR' => '',
        'petugasSBARCode' => '',
        'profession' => '',
        'sbar' => ['situation' => '', 'background' => '', 'assessment' => '', 'recommendation' => ''],
    ];

    public ?string $editingSbarId = null;

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarSbar = $data['sbar'] ?? [];
        $this->regNoPasien = $data['regNo'] ?? null;
        $this->dpjpId = (string) ($data['drId'] ?? '');
        $this->dpjpDesc = (string) ($data['drDesc'] ?? '');
    }
    protected array $renderAreas = ['modal-sbar-ugd'];

    /**
     * rjNo datang lewat PROP dari induk EMR UGD (seksi lahir di dalam @if($rjNo)),
     * bukan lagi lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk pemanggil dari luar modal.
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-sbar-ugd']);

        if (filled($rjNo)) {
            $this->open($rjNo);
        }
    }

    #[On('open-rm-sbar-ugd')]
    public function open(int $rjNo): void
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

        $role = $this->profesiSaya();
        $this->activeProfession = in_array($role, ['Dokter', 'Perawat', 'Apoteker', 'Gizi'], true) ? $role : 'Semua';

        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);

        $this->incrementVersion('modal-sbar-ugd');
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
        return 'sbar-ugd-' . ($this->rjNo ?? 'init');
    }

    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        // Dibaca ulang dari DB: petugas lain bisa saja sudah menambah entri / EMR baru saja terkunci.
        $profesiDipilih = $this->activeProfession;
        $this->open($this->rjNo);
        $this->activeProfession = $profesiDipilih; // open() mengembalikan tab profesi ke profesi yang login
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
        $this->editingSbarId = null;
        $this->reset(['formEntrySBAR']);
        $this->resetValidation();
        $this->incrementVersion('modal-sbar-ugd');
        $this->dispatch('sbar-ugd-bersih');
    }

    /* ── Simpan SOAP mem-morph parent EMR → komponen pasif ikut ter-wipe.
       Muat ulang HANYA bila memang ter-wipe (regNoPasien hilang) agar entri berjalan tak reset. ── */
    #[On('refresh-after-ugd.saved')]
    public function reloadAfterUgdSaved(): void
    {
        if (empty($this->rjNo) || !empty($this->regNoPasien)) {
            return;
        }

        $this->open((int) $this->rjNo);
    }

    public function setTglSBAR(): void
    {
        $this->formEntrySBAR['tglSBAR'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->incrementVersion('modal-sbar-ugd');
    }

    #[On('save-rm-sbar-ugd')]
    public function addSBAR(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }

        // Mode edit → alihkan ke update (identitas petugas tetap milik penulis asli).
        if ($this->editingSbarId !== null) {
            $this->updateSBAR();
            return;
        }

        $this->formEntrySBAR['petugasSBAR'] = auth()->user()->myuser_name;
        $this->formEntrySBAR['petugasSBARCode'] = auth()->user()->myuser_code;
        $this->formEntrySBAR['profession'] = $this->profesiSaya();

        $this->validateWithToast();

        $fingerprint = md5(json_encode([$this->formEntrySBAR['tglSBAR'], $this->formEntrySBAR['sbar']], JSON_UNESCAPED_UNICODE));

        try {
            $inserted = false;

            DB::transaction(function () use ($fingerprint, &$inserted) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                if (empty($fresh)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }
                $fresh['sbar'] ??= [];

                if (collect($fresh['sbar'])->first(fn($r) => ($r['fingerprint'] ?? null) === $fingerprint)) {
                    $this->dispatch('toast', type: 'info', message: 'SBAR yang sama sudah tersimpan.');
                    return;
                }

                $fresh['sbar'][] = array_merge($this->formEntrySBAR, [
                    'sbarId' => (string) Str::uuid(),
                    'fingerprint' => $fingerprint,
                ]);

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $inserted = true;

                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah SBAR UGD — entri ' . $this->formEntrySBAR['tglSBAR'] . ' (' . ($this->formEntrySBAR['profession'] ?: '-') . ')', 'MR');
            });

            if ($inserted) {
                $this->closeModal(); // riwayat terbaru langsung terlihat di kartu tab EMR
                $this->afterSave('SBAR berhasil ditambahkan.');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ── Mulai edit: muat entri ke form ── */
    public function editSBAR(string $sbarId): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }

        $sbar = collect($this->daftarSbar)->first(fn($r) => ($r['sbarId'] ?? null) === $sbarId);
        if (!$sbar) {
            $this->dispatch('toast', type: 'error', message: 'SBAR tidak ditemukan.');
            return;
        }

        if (!$this->canEditSbar($sbar)) {
            $this->dispatch('toast', type: 'error', message: 'Hanya pemilik entri atau Admin yang dapat mengedit SBAR.');
            return;
        }

        $this->editingSbarId = $sbarId;
        $this->formEntrySBAR = array_merge($this->formEntrySBAR, [
            'tglSBAR' => $sbar['tglSBAR'] ?? '',
            'petugasSBAR' => $sbar['petugasSBAR'] ?? '',
            'petugasSBARCode' => $sbar['petugasSBARCode'] ?? '',
            'profession' => $sbar['profession'] ?? '',
            'sbar' => $sbar['sbar'] ?? ['situation' => '', 'background' => '', 'assessment' => '', 'recommendation' => ''],
        ]);

        $this->resetValidation();
        $this->incrementVersion('modal-sbar-ugd');
        $this->bukaFormulir();
        $this->dispatch('toast', type: 'info', message: 'Mode edit SBAR — ubah lalu klik Perbarui SBAR.');
    }

    /* ── Pemilik entri (petugasSBARCode === myuser_code), atau role bercentang ugd.sbar.ubahSemua ── */
    private function canEditSbar(array $sbar): bool
    {
        if (auth()->user()->can('ugd.sbar.ubahSemua')) {
            return true;
        }
        $ownerCode = (string) ($sbar['petugasSBARCode'] ?? '');
        return $ownerCode !== '' && $ownerCode === auth()->user()->myuser_code;
    }

    private function updateSBAR(): void
    {
        $this->validateWithToast();

        try {
            $updated = false;

            DB::transaction(function () use (&$updated) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                $list = collect($fresh['sbar'] ?? []);
                $idx = $list->search(fn($r) => ($r['sbarId'] ?? null) === $this->editingSbarId);
                if ($idx === false) {
                    throw new \RuntimeException('SBAR tidak ditemukan.');
                }

                $row = $list->get($idx);

                // Guard ulang terhadap data segar (hindari bypass via state lama).
                if (!$this->canEditSbar($row)) {
                    throw new \RuntimeException('Hanya pemilik entri atau Admin yang dapat mengedit SBAR.');
                }

                // Perbarui konten saja; identitas petugas tetap milik penulis asli.
                $row['tglSBAR'] = $this->formEntrySBAR['tglSBAR'];
                $row['sbar'] = $this->formEntrySBAR['sbar'];
                $row['fingerprint'] = md5(json_encode([$row['tglSBAR'], $row['sbar']], JSON_UNESCAPED_UNICODE));
                // Konten berubah → review/TTD DPJP sebelumnya tidak lagi valid.
                unset($row['reviewDpjp']);

                $list->put($idx, $row);
                $fresh['sbar'] = $list->values()->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $updated = true;

                $this->appendAdminLogUGD((int) $this->rjNo, 'Edit SBAR UGD — entri ' . ($row['tglSBAR'] ?? '-') . ' (' . ($row['profession'] ?: '-') . ')', 'MR');
            });

            if ($updated) {
                $this->closeModal();
                $this->afterSave('SBAR berhasil diperbarui.');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function removeSBAR(string $sbarId): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }

        // Hapus SBAR: hanya level Supervisor (2) ke atas — fungsional (Dokter/Perawat dll)
        // tidak bisa walau pemilik entri.
        if (!auth()->user()->can('ugd.sbar.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak menghapus SBAR.');
            return;
        }

        try {
            DB::transaction(function () use ($sbarId) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                $list = collect($fresh['sbar'] ?? []);
                $idx = $list->search(fn($r) => ($r['sbarId'] ?? null) === $sbarId);

                if ($idx === false) {
                    throw new \RuntimeException('SBAR tidak ditemukan.');
                }

                $row = $list->get($idx);
                $list->forget($idx);
                $fresh['sbar'] = $list->values()->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus SBAR UGD — entri ' . ($row['tglSBAR'] ?? '-') . ' oleh ' . ($row['petugasSBAR'] ?? '-'), 'MR');
            });

            $this->afterSave('SBAR berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ── DPJP UGD = dokter kunjungan (rsview_ugdkasir.dr_id). drId === User.myuser_code ── */
    private function dpjpUgdId(): string
    {
        return $this->dpjpId;
    }

    /* ── Review/TTD SBAR — HANYA DPJP (dokter UGD) / Admin ── */
    public function reviewSbarDpjp(string $sbarId): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }

        $dpjpId = $this->dpjpUgdId();
        $dpjpName = $this->dpjpDesc;
        $bolehReviewSemua = auth()->user()->can('ugd.sbar.reviewSemua');

        if ($dpjpId === '') {
            $this->dispatch('toast', type: 'error', message: 'Dokter UGD belum ditentukan pada kunjungan ini.');
            return;
        }
        if (!$bolehReviewSemua && $dpjpId !== auth()->user()->myuser_code) {
            $this->dispatch('toast', type: 'error', message: 'Hanya DPJP UGD / Admin yang dapat me-review SBAR.');
            return;
        }

        try {
            DB::transaction(function () use ($sbarId, $dpjpId, $dpjpName) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                $list = collect($fresh['sbar'] ?? []);
                $idx = $list->search(fn($r) => ($r['sbarId'] ?? null) === $sbarId);
                if ($idx === false) {
                    throw new \RuntimeException('SBAR tidak ditemukan.');
                }

                $row = $list->get($idx);
                $row['reviewDpjp'] = [
                    'drId' => $dpjpId,
                    'drName' => $dpjpName ?: auth()->user()->myuser_name,
                    'tglReview' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                ];
                $list->put($idx, $row);
                $fresh['sbar'] = $list->values()->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Review SBAR UGD — entri ' . ($row['tglSBAR'] ?? '-') . ' oleh DPJP ' . ($dpjpName ?: '-'), 'MR');
            });

            $this->afterSave('SBAR sudah direview DPJP.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ── Batal review — HANYA DPJP (dokter UGD) / Admin ── */
    public function batalReviewSbarDpjp(string $sbarId): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }

        $dpjpId = $this->dpjpUgdId();
        $bolehReviewSemua = auth()->user()->can('ugd.sbar.reviewSemua');
        if (!$bolehReviewSemua && ($dpjpId === '' || $dpjpId !== auth()->user()->myuser_code)) {
            $this->dispatch('toast', type: 'error', message: 'Hanya DPJP UGD / Admin yang dapat membatalkan review.');
            return;
        }

        try {
            DB::transaction(function () use ($sbarId) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                $list = collect($fresh['sbar'] ?? []);
                $idx = $list->search(fn($r) => ($r['sbarId'] ?? null) === $sbarId);
                if ($idx === false) {
                    throw new \RuntimeException('SBAR tidak ditemukan.');
                }

                $row = $list->get($idx);
                unset($row['reviewDpjp']);
                $list->put($idx, $row);
                $fresh['sbar'] = $list->values()->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Batal review SBAR UGD — entri ' . ($row['tglSBAR'] ?? '-'), 'MR');
            });

            $this->afterSave('Review DPJP dibatalkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ── Cetak PDF satu entri SBAR ── */
    public function printSbar(string $sbarId): mixed
    {
        if (!auth()->user()->can('ugd.sbar.cetak')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak mencetak SBAR.');
            return null;
        }

        $sbar = collect($this->daftarSbar)->first(fn($r) => ($r['sbarId'] ?? null) === $sbarId);
        if (empty($sbar)) {
            $this->dispatch('toast', type: 'error', message: 'SBAR tidak ditemukan.');
            return null;
        }

        $regNo = (string) ($this->regNoPasien ?? '');
        $pasienData = $regNo !== '' ? $this->findDataMasterPasien($regNo) : [];
        if (empty($pasienData)) {
            $this->dispatch('toast', type: 'error', message: 'Data pasien tidak ditemukan.');
            return null;
        }

        $pdf = Pdf::loadView('pages.components.rekam-medis.ugd.cetak-sbar.cetak-sbar-ugd-print', [
            'sbar' => $sbar,
            'dataPasien' => $pasienData,
            // Dokumen dibaca ULANG di sini, bukan disimpan di properti publik: cetak itu aksi
            // jarang, dan nilainya justru paling segar. Cetakan hanya perlu rjDate & drDesc.
            'dataDaftarUGD' => $this->findDataUGD($this->rjNo) ?? [],
        ])->setPaper('A4');

        $filename = 'sbar-ugd-' . ($regNo !== '' ? $regNo : $this->rjNo) . '-' . substr($sbarId, 0, 8) . '.pdf';

        return response()->streamDownload(fn() => print $pdf->output(), $filename);
    }

    public function copySBAR(string $sbarId): void
    {
        $sbar = collect($this->daftarSbar)->first(fn($r) => ($r['sbarId'] ?? null) === $sbarId);

        if (!$sbar) {
            $this->dispatch('toast', type: 'error', message: 'SBAR tidak ditemukan.');
            return;
        }

        // Copy hanya bisa dilakukan oleh profesi yang sama, kecuali role bercentang ugd.sbar.copySemua.
        if (!auth()->user()->can('ugd.sbar.copySemua')) {
            if ($this->profesiSaya() !== ($sbar['profession'] ?? '')) {
                $this->dispatch('toast', type: 'error', message: 'Hanya bisa copy SBAR dari profesi yang sama.');
                return;
            }
        }

        // Copy = entri baru → keluar dari mode edit bila sedang aktif.
        $this->editingSbarId = null;

        $this->formEntrySBAR = array_merge($this->formEntrySBAR, [
            'tglSBAR' => '',
            'petugasSBAR' => '',
            'petugasSBARCode' => '',
            'profession' => '',
            'sbar' => $sbar['sbar'] ?? ['situation' => '', 'background' => '', 'assessment' => '', 'recommendation' => ''],
        ]);

        $this->incrementVersion('modal-sbar-ugd');
        $this->bukaFormulir();
        $this->dispatch('toast', type: 'success', message: 'SBAR dicopy ke form.');
    }

    public function getSbarCount(string $profession): int
    {
        $list = $this->daftarSbar;
        if ($profession === 'Semua') {
            return count($list);
        }
        return collect($list)->where('profession', $profession)->count();
    }

    /* ── Nama role bisa punya spasi ekor (data legacy) → selalu trim ── */
    private function profesiSaya(): string
    {
        return trim((string) auth()->user()->profesiKlinis());
    }

    protected function rules(): array
    {
        return [
            'formEntrySBAR.tglSBAR' => 'required|date_format:d/m/Y H:i:s',
            'formEntrySBAR.sbar.situation' => 'required|string|max:2000',
            'formEntrySBAR.sbar.background' => 'required|string|max:2000',
            'formEntrySBAR.sbar.assessment' => 'required|string|max:2000',
            'formEntrySBAR.sbar.recommendation' => 'required|string|max:2000',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntrySBAR.tglSBAR.required' => ':attribute wajib diisi.',
            'formEntrySBAR.tglSBAR.date_format' => ':attribute harus format dd/mm/yyyy HH:ii:ss.',
            'formEntrySBAR.sbar.situation.required' => ':attribute wajib diisi.',
            'formEntrySBAR.sbar.situation.max' => ':attribute maksimal :max karakter.',
            'formEntrySBAR.sbar.background.required' => ':attribute wajib diisi.',
            'formEntrySBAR.sbar.background.max' => ':attribute maksimal :max karakter.',
            'formEntrySBAR.sbar.assessment.required' => ':attribute wajib diisi.',
            'formEntrySBAR.sbar.assessment.max' => ':attribute maksimal :max karakter.',
            'formEntrySBAR.sbar.recommendation.required' => ':attribute wajib diisi.',
            'formEntrySBAR.sbar.recommendation.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntrySBAR.sbar.situation' => 'Subjective (S)',
            'formEntrySBAR.sbar.background' => 'Objective (O)',
            'formEntrySBAR.sbar.assessment' => 'Assessment (A)',
            'formEntrySBAR.sbar.recommendation' => 'Plan (P)',
            'formEntrySBAR.tglSBAR' => 'Tanggal SBAR',
        ];
    }

    private function afterSave(string $msg): void
    {
        $this->incrementVersion('modal-sbar-ugd');
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->daftarSbar = [];
        $this->regNoPasien = null;
        $this->dpjpId = '';
        $this->dpjpDesc = '';
        $this->activeProfession = 'Semua';
        $this->editingSbarId = null;
        $this->reset(['formEntrySBAR']);
    }
};
?>

{{-- Kartu di tab = riwayat + aksinya; tombolnya membuka modal penuh yang HANYA berisi formulir.
     Isian di modal ditahan di sini supaya tidak menandai tab EMR "belum disimpan": simpannya di modal. --}}
<div x-on:input.stop x-on:change.stop>
    <x-modul-dokumen.kartu judul="SBAR" :jumlah="count($daftarSbar)" satuan="catatan"
        tombol="Isi SBAR" :nonaktif="blank($regNoPasien) || $isFormLocked">
        @if ($isFormLocked)
            <x-slot:badge><x-badge variant="danger" class="shrink-0 whitespace-nowrap">Read Only</x-badge></x-slot:badge>
        @endif
        <x-slot:deskripsi>Komunikasi antar petugas tentang kondisi pasien, direview DPJP.</x-slot:deskripsi>
        <x-tabs variant="underline" class="flex-wrap gap-2">
            @foreach ($professionTabs as $profesi)
                @php $jumlahCatatan = $this->getSbarCount($profesi); @endphp
                <x-tab :active="$activeProfession === $profesi" wire:key="sbar-tab-kartu-{{ $profesi }}"
                    wire:click="$set('activeProfession', '{{ $profesi }}')">
                    {{ $profesi }}@if ($jumlahCatatan > 0) ({{ $jumlahCatatan }})@endif
                </x-tab>
            @endforeach
        </x-tabs>
        {{-- List SBAR --}}
        <div class="pr-1 space-y-3 overflow-y-auto max-h-[32rem]">
            @php
                // Urut tanggal SBAR desc (terbaru di atas) untuk semua tab profesi.
                $allSbar = collect($daftarSbar)
                    ->sortByDesc(fn($c) => Carbon::createFromFormat('d/m/Y H:i:s', ($c['tglSBAR'] ?? '') ?: '01/01/2000 00:00:00')->timestamp)
                    ->values()
                    ->all();
                $filtered =
                    $activeProfession === 'Semua'
                        ? $allSbar
                        : array_values(
                            array_filter($allSbar, fn($c) => ($c['profession'] ?? '') === $activeProfession),
                        );

                // DPJP UGD = dokter kunjungan. Hanya dia (atau Admin) yang boleh review/TTD SBAR.
                $dpjpUgdId = $dpjpId;
                $isDpjpUgd = $dpjpUgdId !== '' && $dpjpUgdId === auth()->user()->myuser_code;
                $canReviewDpjp = $dpjpUgdId !== '' && ($isDpjpUgd || auth()->user()->can('ugd.sbar.reviewSemua'));
            @endphp

            @forelse ($filtered as $idx => $sbar)
                <div wire:key="sbar-ugd-{{ $sbar['sbarId'] ?? $idx }}-{{ $this->renderKey('modal-sbar-ugd') }}"
                    class="border border-hairline dark:border-gray-700 rounded-lg overflow-hidden bg-canvas dark:bg-gray-800">

                    <div
                        class="flex items-center justify-between px-4 py-2.5
            bg-surface-soft dark:bg-gray-700/60 border-b border-hairline-soft dark:border-gray-700">
                        <div class="flex items-center gap-2 text-sm">
                            @php
                                $profColor = match ($sbar['profession'] ?? '') {
                                    'Dokter' => 'bg-blue-100 text-blue-700',
                                    'Perawat' => 'bg-green-100 text-green-700',
                                    'Apoteker' => 'bg-rose-100 text-error',
                                    'Gizi' => 'bg-orange-100 text-orange-700',
                                    default => 'bg-surface-soft text-muted',
                                };
                            @endphp
                            <span class="px-2 py-0.5 rounded-full text-sm font-bold {{ $profColor }}">
                                {{ $sbar['profession'] ?? '-' }}
                            </span>
                            <span class="font-semibold text-body dark:text-gray-200">
                                {{ $sbar['petugasSBAR'] ?? '-' }}
                            </span>
                            <span class="font-mono text-muted dark:text-gray-300">{{ $sbar['tglSBAR'] ?? '-' }}</span>
                        </div>

                        <div class="flex items-center gap-2">
                            @if (!empty($sbar['reviewDpjp']['drName']))
                                <div class="flex flex-col items-end leading-tight">
                                    <span
                                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-sm font-medium bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"
                                        title="Direview DPJP: {{ $sbar['reviewDpjp']['drName'] }} — {{ $sbar['reviewDpjp']['tglReview'] ?? '' }}">
                                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        Sudah direview oleh {{ $sbar['reviewDpjp']['drName'] }}
                                    </span>
                                    @if (!empty($sbar['reviewDpjp']['tglReview']))
                                        <span
                                            class="text-sm font-mono text-muted-soft dark:text-gray-500 mt-0.5">{{ $sbar['reviewDpjp']['tglReview'] }}</span>
                                    @endif
                                </div>
                            @endif

                            @can('ugd.sbar.cetak')
                                <x-cetak-button wire:click="printSbar('{{ $sbar['sbarId'] }}')" title="Cetak SBAR" />
                            @endcan

                            @if (!$isFormLocked)
                                @php
                                    $myRole = trim((string) auth()->user()->profesiKlinis());
                                    $sbarRole = $sbar['profession'] ?? '';
                                    // Hapus SBAR: hanya level Supervisor (2) ke atas — fungsional (Dokter/Perawat dll)
                                    // tidak bisa, walau pemilik entri.
                                    $canDelete = auth()->user()->can('ugd.sbar.hapus');
                                    $canCopy = auth()->user()->can('ugd.sbar.copySemua') || $myRole === $sbarRole;
                                    // Edit: pemilik entri (petugasSBARCode), atau role bercentang ugd.sbar.ubahSemua
                                    $ownerCode = (string) ($sbar['petugasSBARCode'] ?? '');
                                    $canEdit = auth()->user()->can('ugd.sbar.ubahSemua') || ($ownerCode !== '' && $ownerCode === auth()->user()->myuser_code);
                                @endphp
                                <div class="flex gap-1.5">
                                    @if ($canReviewDpjp)
                                        @if (empty($sbar['reviewDpjp']['drName']))
                                            <x-outline-button type="button"
                                                wire:click="reviewSbarDpjp('{{ $sbar['sbarId'] }}')"
                                                wire:confirm="Review & TTD SBAR ini sebagai DPJP?"
                                                wire:loading.attr="disabled"
                                                title="Review / TTD DPJP">
                                                <span class="inline-flex items-center gap-1">
                                                    <x-ikon nama="setujui" ukuran="w-5 h-5" />
                                                    <span class="text-sm font-semibold">Review DPJP</span>
                                                </span>
                                            </x-outline-button>
                                        @else
                                            <x-secondary-button type="button"
                                                wire:click="batalReviewSbarDpjp('{{ $sbar['sbarId'] }}')"
                                                wire:confirm="Batalkan review DPJP pada SBAR ini?"
                                                wire:loading.attr="disabled"
                                                title="Batal review DPJP">
                                                <span class="inline-flex items-center gap-1">
                                                    <x-ikon nama="batal" ukuran="w-5 h-5" />
                                                    <span class="text-sm font-semibold">Batal Review</span>
                                                </span>
                                            </x-secondary-button>
                                        @endif
                                    @endif
                                    @if ($canEdit)
                                        <x-outline-button type="button"
                                            wire:click="editSBAR('{{ $sbar['sbarId'] }}')"
                                            wire:loading.attr="disabled"
                                            class="!text-indigo-600 !bg-indigo-50 !border-indigo-200 hover:!bg-indigo-100 hover:!text-indigo-700 hover:!border-indigo-300 dark:!text-indigo-400 dark:!bg-indigo-900/20 dark:!border-indigo-800/30 dark:hover:!bg-indigo-900/30 dark:hover:!text-indigo-300"
                                            title="Edit SBAR">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="2"
                                                    d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                            </svg>
                                        </x-outline-button>
                                    @endif
                                    @if ($canCopy)
                                        <x-outline-button type="button"
                                            wire:click="copySBAR('{{ $sbar['sbarId'] }}')"
                                            wire:loading.attr="disabled"
                                            class="!text-blue-600 !bg-blue-50 !border-blue-200 hover:!bg-blue-100 hover:!text-blue-700 hover:!border-blue-300 dark:!text-blue-400 dark:!bg-blue-900/20 dark:!border-blue-800/30 dark:hover:!bg-blue-900/30 dark:hover:!text-blue-300"
                                            title="Copy ke form">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    stroke-width="2"
                                                    d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                            </svg>
                                        </x-outline-button>
                                    @endif
                                    @if ($canDelete)
                                        {{-- Hapus dijauhkan dari Cetak/Edit/Copy (garis pemisah) supaya tak tersalah klik;
                                             konfirmasi modal menyebut entri yang akan dihapus. --}}
                                        <span class="pl-4 ml-4 border-l border-hairline dark:border-gray-700">
                                            <x-hapus-button action="removeSBAR('{{ $sbar['sbarId'] }}')" title="Hapus SBAR"
                                                message="SBAR {{ $sbar['profession'] ?? '' }} oleh {{ $sbar['petugasSBAR'] ?? '-' }} ({{ $sbar['tglSBAR'] ?? '-' }}) akan dihapus. Lanjutkan?" />
                                        </span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="px-4 py-3 space-y-2 text-sm">
                        <div class="grid grid-cols-2 gap-3">
                            @php
                                $sbarStyles = [
                                    'situation'      => ['lbl' => 'S', 'name' => 'Subjective', 'wrap' => 'border-l-4 border-blue-500 bg-blue-50/40 dark:bg-blue-900/10', 'text' => 'text-blue-700 dark:text-blue-400'],
                                    'background'     => ['lbl' => 'O', 'name' => 'Objective', 'wrap' => 'border-l-4 border-emerald-500 bg-emerald-50/40 dark:bg-emerald-900/10', 'text' => 'text-success dark:text-success'],
                                    'assessment'     => ['lbl' => 'A', 'name' => 'Assessment',     'wrap' => 'border-l-4 border-amber-500 bg-amber-50/40 dark:bg-amber-900/10', 'text' => 'text-amber-700 dark:text-amber-400'],
                                    'recommendation' => ['lbl' => 'P', 'name' => 'Plan', 'wrap' => 'border-l-4 border-rose-500 bg-rose-50/40 dark:bg-rose-900/10', 'text' => 'text-error dark:text-rose-400'],
                                ];
                            @endphp
                            @foreach ($sbarStyles as $k => $s)
                                <div class="{{ $s['wrap'] }} pl-3 py-1 rounded-r-md">
                                    <span class="font-bold {{ $s['text'] }}">{{ $s['lbl'] }}</span>
                                    <span class="text-muted"> — {{ $s['name'] }}</span>
                                    <p class="mt-0.5 text-body dark:text-gray-300 whitespace-pre-wrap leading-relaxed">
                                        {{ trim($sbar['sbar'][$k] ?? '') ?: '-' }}</p>
                                </div>
                            @endforeach
                        </div>
                    </div>

                </div>
            @empty
                <p wire:key="sbar-ugd-empty-{{ $activeProfession }}-{{ $this->renderKey('modal-sbar-ugd') }}"
                    class="text-sm text-center text-muted-soft py-6">
                    @if ($activeProfession === 'Semua')
                        Belum ada SBAR.
                    @else
                        Belum ada SBAR dari <strong>{{ $activeProfession }}</strong>.
                    @endif
                </p>
            @endforelse

        </div>
    </x-modul-dokumen.kartu>

    <x-modal :name="$this->namaModal()" size="full" height="full">
        @if ($modalTerbuka)
            <x-tabbed-dirty-modal-content :name="$this->namaModal()" :wireKey="$this->namaModal() . '-isi'" wrapperClass="flex flex-col min-h-full"
                :tabs="[['key' => 'formulir', 'label' => 'SBAR', 'saveEvent' => 'save-rm-sbar-ugd']]">

                {{-- Server memberi tahu formulir sudah tersimpan / dikosongkan → penanda "belum disimpan" dicabut --}}
                <div class="hidden" x-on:sbar-ugd-bersih.window="markClean('formulir')"></div>

                <x-modul-dokumen.header judul="SBAR"
                    ikon="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"
                    jalur="UGD" :jumlah="count($daftarSbar)" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                    Isi satu catatan, lalu Simpan.
                </x-modul-dokumen.header>

                <div class="px-4 pt-2">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo" wire:key="sbar-display-pasien-{{ $rjNo }}" />
                </div>

                    <div class="flex-1 p-4" wire:key="{{ $this->renderKey('modal-sbar-ugd', [$rjNo ?? 'new']) }}"
                        x-effect="if (show) setTimeout(() => [...$el.querySelectorAll('input:not([type=checkbox]):not([disabled]), select, textarea')].find(isian => isian.offsetParent)?.focus(), 150)"
                        x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
                        <x-border-form>
                            <div class="space-y-3">
                <div class="flex flex-wrap items-start gap-3">
                    <x-input-label value="Tanggal SBAR *" class="pt-2.5" />
                    <div class="w-64">
                        <x-text-input wire:model="formEntrySBAR.tglSBAR" class="w-full font-mono"
                            placeholder="dd/mm/yyyy hh:mm:ss" :error="$errors->has('formEntrySBAR.tglSBAR')" />
                        <x-input-error :messages="$errors->get('formEntrySBAR.tglSBAR')" class="mt-1" />
                    </div>
                    <x-now-button wire:click="setTglSBAR" />
                    @if ($editingSbarId)
                        <div class="flex items-center flex-1 gap-3 px-4 py-2.5 rounded-lg
                                bg-indigo-50 border border-indigo-200 text-indigo-800
                                dark:bg-indigo-900/20 dark:border-indigo-700 dark:text-indigo-300 text-sm">
                            <span class="inline-flex items-center gap-2">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                Mengedit SBAR milik <strong>{{ $formEntrySBAR['petugasSBAR'] ?: '-' }}</strong> — ubah lalu klik <strong>Perbarui SBAR</strong>.
                            </span>
                        </div>
                    @endif
                </div>

                <div class="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-4">
                    @foreach ([
                        ['situation', 'S — Subjective *', "Keluhan / yang disampaikan pasien atau keluarga. Cth: 'Pasien mengeluh ... sejak ...'"],
                        ['background', 'O — Objective *', "Hasil pemeriksaan: TTV, fisik, penunjang. Cth: 'TD .../..., N ..., SpO2 ...%, lab ...'"],
                        ['assessment', 'A — Assessment *', "Penilaian klinis / masalah / diagnosis. Cth: 'Suspek ..., kondisi ...'"],
                        ['recommendation', 'P — Plan *', "Rencana tindakan / terapi / tindak lanjut. Cth: 'Mohon visit/order ... cito'"],
                    ] as [$key, $label, $hint])
                        <div>
                            <x-input-label value="{{ $label }}" />
                            <x-textarea wire:model="formEntrySBAR.sbar.{{ $key }}" class="w-full mt-1" rows="6"
                                :error="$errors->has('formEntrySBAR.sbar.' . $key)" placeholder="{{ $hint }}" />
                            <x-input-error :messages="$errors->get('formEntrySBAR.sbar.' . $key)" class="mt-1" />
                        </div>
                    @endforeach
                </div>
                            </div>
                        </x-border-form>
                    </div>

                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <p class="mr-auto text-sm text-muted dark:text-gray-400">Simpan menyimpan catatan dan menutup.</p>
                        <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        <x-primary-button type="button" wire:click="addSBAR" wire:target="addSBAR"
                            wire:loading.attr="disabled" class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="simpan" ukuran="w-5 h-5" /> {{ $editingSbarId ? 'Perbarui SBAR' : 'Simpan' }}</x-primary-button>
                    </div>
                </div>
            </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

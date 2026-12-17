<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/riwayat-obstetri-ugd/rm-riwayat-obstetri-ugd-actions.blade.php
// Port dari RI (riwayat-obstetri-ri) — blade cetak DIPAKAI BERSAMA RI (satu formulir satu kode RM).
// Ubah logika di RI = ubah juga salinan UGD ini.
// Dokumen VK/Kebidanan — Riwayat Obstetri (RM 44.b).
// Header G-P-A + tabel riwayat kehamilan lalu (repeating rows, nested di dalam tiap entri).
// Pola: multi-entri (Draft + Lanjutkan Pengisian + TTD-Kunci + Lihat read-only + tabel expandable),
// disimpan FLAT ke datadaftarugd_json → $data['riwayatObstetriUGD'][] (tiap entri = 1 catatan G-P-A + rows).
// Kunci entri stabil = createdAt. TTD = stempel nama user login (ttdSaya = FINALIZE/kunci), tanpa TTD gambar.

use Livewire\Component;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\TtdUser;

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $rjNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-riwayat-obstetri-ugd'];

    /** Key penyimpanan di datadaftarugd_json */
    private string $jsonKey = 'riwayatObstetriUGD';

    public array $newForm = [
        'gravida' => '',
        'para'    => '',
        'abortus' => '',
        'ttd'     => '',   // nama penanda-tangan (myuser_name)
        'ttdDate' => '',   // tgl/jam TTD (d/m/Y H:i:s)
        'ttdCode' => '',   // myuser_code penanda-tangan
        'rows'    => [],    // tabel riwayat kehamilan lalu (nested di dalam entri)
    ];

    public array $entriList = [];

    // Kunci entri yang sedang diedit (createdAt = kunci stabil, di-set saat entri pertama dibuat).
    // null = sedang membuat entri baru.
    public ?string $editingKey = null;

    // Layar aktif di modal: 'daftar' (grid entri) atau 'form' (tambah/edit/lihat).
    // Formulir sengaja tidak nongkrong bersama daftarnya: dulu ia ikut tampil terus lalu
    // dikosongkan diam-diam sesudah tersimpan, dan petugas yang mengira itu masih formulir
    // yang tadi diisi mengetik ulang — tersimpan sebagai draft baru.
    public string $layar = 'daftar';

    // true = entri terkunci sedang ditampilkan di form dalam mode read-only (lihat saja, tak bisa edit).
    public bool $viewOnly = false;

    protected function rules(): array
    {
        return [];
    }

    protected function messages(): array
    {
        return [
            'barisKehamilan.required' => ':attribute wajib diisi.',
            'barisKehamilan.max' => ':attribute maksimal :max karakter.',
            'barisCaraPersalinan.max' => ':attribute maksimal :max karakter.',
            'barisTempat.max' => ':attribute maksimal :max karakter.',
            'barisPenolong.max' => ':attribute maksimal :max karakter.',
            'barisKomplikasi.max' => ':attribute maksimal :max karakter.',
            'barisJenisKelaminAnak.max' => ':attribute maksimal :max karakter.',
            'barisKeadaanAnak.max' => ':attribute maksimal :max karakter.',
            'barisUmurAnak.max' => ':attribute maksimal :max karakter.',
            'barisKeterangan.max' => ':attribute maksimal :max karakter.',
            'barisBbl.numeric' => ':attribute harus berupa angka.',
        ];
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-riwayat-obstetri-ugd']);

        if ($this->rjNo) {
            $data = $this->findDataUGD($this->rjNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $disabled;
            }
        }
    }

    /* ===============================
     | OPEN / CLOSE MODAL
     =============================== */
    public function openModal(): void
    {
        if (!$this->rjNo || $this->disabled) {
            return;
        }

        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();

        $data = $this->findDataUGD($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $this->disabled;

        $this->incrementVersion('modal-riwayat-obstetri-ugd');
        $this->layar = 'daftar';
        $this->dispatch('open-modal', name: 'riwayat-obstetri-ugd');
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'riwayat-obstetri-ugd');
    }

    /* ===============================
     | BARIS RIWAYAT KEHAMILAN LALU (nested di dalam entri)
     =============================== */
    private function emptyRow(): array
    {
        return [
            'kehamilan'        => '',   // Aterm | Prematur | Imatur | Abortus
            'caraPersalinan'   => '',   // Spontan | Tindakan | Operasi
            'tempat'           => '',   // Rumah | PKM | Klinik | RS
            'penolong'         => '',   // Dukun | Bidan | Perawat | Dokter | Lain
            'komplikasi'       => '',
            'jenisKelaminAnak' => '',   // L | P
            'keadaanAnak'      => '',   // Hidup | Mati
            'umurAnak'         => '',
            'bbl'              => '',    // gram
            'keterangan'       => '',
            // Petugas penambah baris — di-stempel otomatis saat Tambah (pola Obat & Cairan RI).
            'petugas'          => '',   // myuser_name saat baris ditambahkan
            'petugasCode'      => '',   // myuser_code saat baris ditambahkan
        ];
    }

    // Field entri baris — diisi di atas tabel, lalu ditambahkan lewat tombol Tambah.
    public string $barisKehamilan = '';
    public string $barisCaraPersalinan = '';
    public string $barisTempat = '';
    public string $barisPenolong = '';
    public string $barisKomplikasi = '';
    public string $barisJenisKelaminAnak = '';
    public string $barisKeadaanAnak = '';
    public string $barisUmurAnak = '';
    public string $barisBbl = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->entriList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }
    public string $barisKeterangan = '';

    // Baris lama bisa saja belum punya semua kolom — lengkapi dengan bentuk baris kosong.
    private function normalizeRows(array $entry): array
    {
        $daftarBaris = $entry['rows'] ?? [];
        if (!is_array($daftarBaris)) {
            return [];
        }

        return array_values(
            array_map(
                fn($baris) => array_replace($this->emptyRow(), is_array($baris) ? $baris : []),
                $daftarBaris,
            ),
        );
    }

    private function resetBarisInput(): void
    {
        $this->barisKehamilan = '';
        $this->barisCaraPersalinan = '';
        $this->barisTempat = '';
        $this->barisPenolong = '';
        $this->barisKomplikasi = '';
        $this->barisJenisKelaminAnak = '';
        $this->barisKeadaanAnak = '';
        $this->barisUmurAnak = '';
        $this->barisBbl = '';
        $this->barisKeterangan = '';
    }

    public function tambahBaris(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }

        // validate() didahulukan supaya field yang kosong tetap ditandai merah.
        $this->validateWithToast(
            [
                'barisKehamilan' => ['required', 'string', 'max:50'],
                'barisCaraPersalinan' => ['nullable', 'string', 'max:50'],
                'barisTempat' => ['nullable', 'string', 'max:50'],
                'barisPenolong' => ['nullable', 'string', 'max:50'],
                'barisKomplikasi' => ['nullable', 'string', 'max:200'],
                'barisJenisKelaminAnak' => ['nullable', 'string', 'max:10'],
                'barisKeadaanAnak' => ['nullable', 'string', 'max:20'],
                'barisUmurAnak' => ['nullable', 'string', 'max:50'],
                'barisBbl' => ['nullable', 'numeric'],
                'barisKeterangan' => ['nullable', 'string', 'max:200'],
            ],
            [],
            [
                'barisKehamilan' => 'Kehamilan',
                'barisCaraPersalinan' => 'Cara Persalinan',
                'barisTempat' => 'Tempat',
                'barisPenolong' => 'Penolong',
                'barisKomplikasi' => 'Komplikasi',
                'barisJenisKelaminAnak' => 'Jenis Kelamin Anak',
                'barisKeadaanAnak' => 'Keadaan Anak',
                'barisUmurAnak' => 'Umur Anak',
                'barisBbl' => 'Berat Badan Lahir',
                'barisKeterangan' => 'Keterangan',
            ],
        );

        $daftarBaris = $this->normalizeRows($this->newForm);
        $daftarBaris[] = array_replace($this->emptyRow(), [
            'kehamilan' => $this->barisKehamilan,
            'caraPersalinan' => $this->barisCaraPersalinan,
            'tempat' => $this->barisTempat,
            'penolong' => $this->barisPenolong,
            'komplikasi' => $this->barisKomplikasi,
            'jenisKelaminAnak' => $this->barisJenisKelaminAnak,
            'keadaanAnak' => $this->barisKeadaanAnak,
            'umurAnak' => $this->barisUmurAnak,
            'bbl' => $this->barisBbl,
            'keterangan' => $this->barisKeterangan,
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ]);
        $this->newForm['rows'] = $daftarBaris;

        $this->resetBarisInput();
    }

    public function hapusBaris(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $daftarBaris = $this->normalizeRows($this->newForm);
        unset($daftarBaris[$index]);
        $this->newForm['rows'] = array_values($daftarBaris);
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    // Entri dianggap FINAL/terkunci bila flag finalized true; entri lama (tanpa flag) yang sudah
    // ada TTD (nama penanda) dianggap final (kompatibilitas data lama).
    public function entryIsFinal(array $entri): bool
    {
        return array_key_exists('finalized', $entri) ? (bool) $entri['finalized'] : !empty($entri['ttd']);
    }

    // Susun array entri dari state form. $key = createdAt (kunci stabil); $finalized = status kunci.
    private function buildEntry(string $key, bool $finalized): array
    {
        return [
            'gravida'   => $this->newForm['gravida'] ?? '',
            'para'      => $this->newForm['para'] ?? '',
            'abortus'   => $this->newForm['abortus'] ?? '',
            'rows'      => $this->normalizeRows($this->newForm),
            'ttd'       => $this->newForm['ttd'] ?? '',
            'ttdCode'   => $this->newForm['ttdCode'] ?? '',
            'ttdDate'   => $this->newForm['ttdDate'] ?? '',
            'createdAt' => $key,
            'finalized' => $finalized,
        ];
    }

    // Cek: minimal G/P/A terisi atau ada minimal 1 baris riwayat kehamilan.
    private function adaIsiInti(): bool
    {
        if (collect(['gravida', 'para', 'abortus'])->contains(fn($k) => filled($this->newForm[$k] ?? null))) {
            return true;
        }
        return !empty($this->newForm['rows']);
    }

    // Simpan entri (add/update by createdAt) dengan status $finalized. Dipakai draft & kunci.
    private function persistEntry(string $key, bool $finalized, string $logVerb): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb) {
            $this->lockUGDRow($this->rjNo);

            $fresh = $this->findDataUGD($this->rjNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($fresh[$this->jsonKey]) || !is_array($fresh[$this->jsonKey])) {
                $fresh[$this->jsonKey] = [];
            }

            $list = $fresh[$this->jsonKey];
            $idx = collect($list)->search(fn($it) => ($it['createdAt'] ?? '') === $key);
            if ($idx === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$idx] = $entry;
            }
            $fresh[$this->jsonKey] = array_values($list);

            $this->updateJsonUGD((int) $this->rjNo, $fresh);
            $this->muatDariDokumen($fresh);

            $gpa = 'G' . (($entry['gravida'] ?? '') ?: '-') . 'P' . (($entry['para'] ?? '') ?: '-') . 'A' . (($entry['abortus'] ?? '') ?: '-');
            $this->appendAdminLogUGD((int) $this->rjNo, $logVerb . ' Riwayat Obstetri — ' . $gpa . ' (' . $key . ')', 'MR');
        });
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa wajib TTD)
     =============================== */
    public function saveDraft(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if (!$this->adaIsiInti()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal G/P/A atau tambah salah satu baris riwayat kehamilan.');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->editingKey = $key; // lanjut edit entri yang sama, tidak buat duplikat
            $this->incrementVersion('modal-riwayat-obstetri-ugd');
            $this->dispatch('toast', type: 'success', message: 'Draft tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD PETUGAS = FINALIZE (kunci entri)
     | Stempel nama user login + tgl/jam → kunci entri.
     =============================== */
    public function ttdSaya(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if (!$this->adaIsiInti()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal G/P/A atau baris riwayat kehamilan sebelum TTD.');
            return;
        }

        // Stempel TTD petugas = user login.
        $this->newForm['ttd']     = auth()->user()->myuser_name ?? '';
        $this->newForm['ttdCode'] = auth()->user()->myuser_code ?? '';
        $this->newForm['ttdDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, true, 'Kunci (TTD)');
            $this->resetNewForm();
            $this->editingKey = null;
            $this->viewOnly = false;
            $this->incrementVersion('modal-riwayat-obstetri-ugd');
            $this->dispatch('toast', type: 'success', message: 'Riwayat obstetri ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    /** Batalkan TTD pada form (saat draft/edit, sebelum finalize benar-benar tersimpan). */
    public function hapusTtd(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['ttd']     = '';
        $this->newForm['ttdCode'] = '';
        $this->newForm['ttdDate'] = '';
    }

    /* ===============================
     | BUKA KUNCI (Gate ugd.dokumen.bukaKunci) — cabut TTD petugas, entri kembali Draft.
     =============================== */
    public function bukaKunci(string $createdAt): void
    {
        if (!auth()->user()?->can('ugd.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $list = is_array($fresh[$this->jsonKey] ?? null) ? $fresh[$this->jsonKey] : [];
                $index = collect($list)->search(fn($item) => ($item['createdAt'] ?? '') === $createdAt);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $list[$index]['finalized'] = false;
                $list[$index]['ttd'] = '';
                $list[$index]['ttdCode'] = '';
                $list[$index]['ttdDate'] = '';
                $fresh[$this->jsonKey] = array_values($list);

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogUGD((int) $this->rjNo, 'Buka kunci Riwayat Obstetri (' . $createdAt . ') oleh ' . $pembukaKunci . ' — TTD petugas dicabut', 'MR');
            });

            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }
            $this->incrementVersion('modal-riwayat-obstetri-ugd');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD petugas dicabut, entri kembali Draft.');
        } catch (\RuntimeException $exception) {
            $this->dispatch('toast', type: 'error', message: $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $exception->getMessage());
        }
    }

    /* ===============================
     | EDIT / LIHAT / BATAL entri
     =============================== */
    // Muat 1 entri ke form atas (dipakai edit draft & lihat entri terkunci). TANPA TTD gambar.
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        foreach ($this->newForm as $k => $v) {
            $this->newForm[$k] = $entry[$k] ?? (is_array($v) ? [] : '');
        }
        $this->newForm['rows'] = $this->normalizeRows($this->newForm);
        $this->resetBarisInput();
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-riwayat-obstetri-ugd');
    }

    public function editEntry(string $key): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->entriList)->firstWhere('createdAt', $key);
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
        $entry = collect($this->entriList)->firstWhere('createdAt', $key);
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
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-riwayat-obstetri-ugd');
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

    private function resetNewForm(): void
    {
        $this->newForm = [
            'gravida' => '',
            'para'    => '',
            'abortus' => '',
            'ttd'     => '',
            'ttdCode' => '',
            'ttdDate' => '',
            'rows'    => [],
        ];
        $this->resetBarisInput();
        $this->layar = 'daftar';   // mengosongkan formulir = kembali ke daftar
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->entriList = [];
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
    }

    /* ===============================
     | HAPUS entri (final atau draft)
     =============================== */
    public function hapus(string $createdAt): void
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
            DB::transaction(function () use ($createdAt) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $fresh[$this->jsonKey] = collect($fresh[$this->jsonKey] ?? [])
                    ->reject(fn($entri) => ($entri['createdAt'] ?? null) === $createdAt)
                    ->values()
                    ->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Riwayat Obstetri — ' . $createdAt, 'MR');
            });

            // Jika entri yang dihapus sedang di form, kosongkan form.
            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-riwayat-obstetri-ugd');
            $this->dispatch('toast', type: 'success', message: 'Entri dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK (per-entri by createdAt)
     =============================== */
    public function cetak(string $createdAt)
    {
        $entry = collect($this->entriList)->firstWhere('createdAt', $createdAt);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Data riwayat obstetri tidak ditemukan.');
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

            // TTD (myuser_code -> myuser_ttd_image) untuk stempel di cetakan
            $ttdPath = null;
            $ttdCode = $entry['ttdCode'] ?? null;
            if ($ttdCode) {
                $ttdImg = DB::table('users')->where('myuser_code', $ttdCode)->value('myuser_ttd_image');
                if (!empty($ttdImg) && file_exists(TtdUser::pathBerkas($ttdImg))) {
                    $ttdPath = TtdUser::pathBerkas($ttdImg);
                }
            }

            $data = array_merge($pasien, [
                'ttdPath'      => $ttdPath,
                'dataRi'       => $this->findDataUGD($this->rjNo) ?: [],
                'form'         => $entry,
                'identitasRs'  => $identitasRs,
                'tglCetak'     => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.riwayat-obstetri-ri.cetak-riwayat-obstetri-ri-print', ['data' => $data])->setPaper('A4', 'landscape');

            return response()->streamDownload(fn() => print $pdf->output(), 'riwayat-obstetri-ugd-' . ($pasien['regNo'] ?? $this->rjNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php $roCount = count($entriList ?? []); @endphp
    <x-modul-dokumen.kartu judul="Riwayat Obstetri"
        :jumlah="$roCount"
        satuan="entri"
        :nonaktif="$disabled || !$rjNo">
        <x-slot:deskripsi>Riwayat kehamilan/persalinan yang lalu (RM 44.b) — tabel per kehamilan: cara persalinan, tempat, penolong, komplikasi, keadaan &amp; keterangan anak. Header G-P-A. Diisi Bidan/Dokter.</x-slot:deskripsi>
        <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
            <table class="min-w-full text-sm">
                <thead class="bg-surface-card dark:bg-gray-800">
                    <tr class="text-xs font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                        <th class="px-3 py-2 border-b">Waktu</th>
                        <th class="px-3 py-2 border-b">G-P-A</th>
                        <th class="px-3 py-2 border-b">Petugas (TTD)</th>
                        <th class="px-3 py-2 text-center border-b">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (collect($entriList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->values()->all() as $entri)
                        <tr class="border-b border-hairline dark:border-gray-700">
                            <td class="px-3 py-2 font-medium text-ink dark:text-gray-200">{{ $entri['createdAt'] ?? '-' }}</td>
                            <td class="px-3 py-2 text-muted dark:text-gray-400">G{{ ($entri['gravida'] ?? '') ?: '-' }}P{{ ($entri['para'] ?? '') ?: '-' }}A{{ ($entri['abortus'] ?? '') ?: '-' }}</td>
                            <td class="px-3 py-2 text-muted dark:text-gray-400">
                                <x-modul-dokumen.status-ttd :nama="$entri['ttd'] ?? ''" gaya="polos" />
                            </td>
                            <td class="px-3 py-2 text-center">
                                <x-modul-dokumen.status-entri :final="$this->entryIsFinal($entri)" />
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
    <x-modal name="riwayat-obstetri-ugd" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full"
             wire:key="{{ $this->renderKey('modal-riwayat-obstetri-ugd', [$rjNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Riwayat Obstetri"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                :jumlah="count($entriList)" :readOnly="$isFormLocked">
                RM 44.b — riwayat kehamilan lalu (VK). Diisi Bidan / Dokter.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="riwayat-obstetri-display-pasien-{{ $rjNo }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                    @if ($isFormLocked)
                        <div class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Mode tampilan saja (read-only) — pasien sudah pulang / form terkunci.
                        </div>
                    @endif

                    @if ($viewOnly)
                        <x-modul-dokumen.banner jenis="lihat" />
                    @elseif ($editingKey && !$isFormLocked)
                        <x-modul-dokumen.banner jenis="lanjut" />
                    @endif

                    {{-- ── FORM ENTRI ── --}}
                    @if ($this->diForm())
                    <fieldset @disabled($formReadOnly) class="space-y-4">

                        {{-- 1. Status Obstetri (G-P-A) --}}
                        <x-border-form title="1. Status Obstetri">
                            <div class="grid grid-cols-3 gap-4 sm:grid-cols-4">
                                <div><x-input-label value="Gravida (G)" /><x-text-input type="number" wire:model="newForm.gravida" class="w-full mt-1" /></div>
                                <div><x-input-label value="Para (P)" /><x-text-input type="number" wire:model="newForm.para" class="w-full mt-1" /></div>
                                <div><x-input-label value="Abortus (A)" /><x-text-input type="number" wire:model="newForm.abortus" class="w-full mt-1" /></div>
                            </div>
                        </x-border-form>

                        {{-- 2. Tabel Riwayat Kehamilan Lalu — isi field di atas, klik Tambah, hasil masuk tabel --}}
                        <x-border-form title="2. Riwayat Kehamilan / Persalinan Yang Lalu">
                            <div class="space-y-2">
                                <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                                    <table class="ds-table ds-table-entri min-w-[1280px]">
                                        <thead>
                                            <tr>
                                                <th class="ds-c w-10">No</th>
                                                <th class="w-32">Kehamilan</th>
                                                <th class="w-36">Cara Persalinan</th>
                                                <th class="w-28">Tempat</th>
                                                <th class="w-32">Penolong</th>
                                                <th class="w-48">Komplikasi</th>
                                                <th class="w-20">JK Anak</th>
                                                <th class="w-28">Keadaan</th>
                                                <th class="w-24">Umur</th>
                                                <th class="w-24">BBL (gr)</th>
                                                <th class="w-56">Keterangan</th>
                                                <th class="w-36">Petugas</th>
                                                <th class="ds-c w-24">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @if (!$formReadOnly)
                                                {{-- Baris ENTRI: sejajar kolom tabel, sekali Tambah langsung masuk daftar --}}
                                                <tr class="align-top bg-surface-soft/70 dark:bg-gray-800/40">
                                                    <td class="ds-c ds-td-meta">+</td>
                                                    <td>
                                                        <x-select-input wire:model="barisKehamilan" :error="$errors->has('barisKehamilan')" class="w-full px-1">
                                                            <option value="">— pilih —</option>
                                                            <option value="Aterm">Aterm</option>
                                                            <option value="Prematur">Prematur</option>
                                                            <option value="Imatur">Imatur</option>
                                                            <option value="Abortus">Abortus</option>
                                                        </x-select-input>
                                                        <x-input-error :messages="$errors->get('barisKehamilan')" class="mt-1" />
                                                    </td>
                                                    <td>
                                                        <x-select-input wire:model="barisCaraPersalinan" :error="$errors->has('barisCaraPersalinan')" class="w-full px-1">
                                                            <option value="">— pilih —</option>
                                                            <option value="Spontan">Spontan</option>
                                                            <option value="Tindakan">Tindakan</option>
                                                            <option value="Operasi">Operasi</option>
                                                        </x-select-input>
                                                    </td>
                                                    <td>
                                                        <x-select-input wire:model="barisTempat" :error="$errors->has('barisTempat')" class="w-full px-1">
                                                            <option value="">— pilih —</option>
                                                            <option value="Rumah">Rumah</option>
                                                            <option value="PKM">PKM</option>
                                                            <option value="Klinik">Klinik</option>
                                                            <option value="RS">RS</option>
                                                        </x-select-input>
                                                    </td>
                                                    <td>
                                                        <x-select-input wire:model="barisPenolong" :error="$errors->has('barisPenolong')" class="w-full px-1">
                                                            <option value="">— pilih —</option>
                                                            <option value="Dukun">Dukun</option>
                                                            <option value="Bidan">Bidan</option>
                                                            <option value="Perawat">Perawat</option>
                                                            <option value="Dokter">Dokter</option>
                                                            <option value="Lain">Lain</option>
                                                        </x-select-input>
                                                    </td>
                                                    <td><x-text-input wire:model="barisKomplikasi" wire:keydown.enter.prevent="tambahBaris" :error="$errors->has('barisKomplikasi')" class="w-full px-2" placeholder="Perdarahan, dll." /></td>
                                                    <td>
                                                        <x-select-input wire:model="barisJenisKelaminAnak" :error="$errors->has('barisJenisKelaminAnak')" class="w-full px-1">
                                                            <option value="">—</option>
                                                            <option value="L">L</option>
                                                            <option value="P">P</option>
                                                        </x-select-input>
                                                    </td>
                                                    <td>
                                                        <x-select-input wire:model="barisKeadaanAnak" :error="$errors->has('barisKeadaanAnak')" class="w-full px-1">
                                                            <option value="">— pilih —</option>
                                                            <option value="Hidup">Hidup</option>
                                                            <option value="Mati">Mati</option>
                                                        </x-select-input>
                                                    </td>
                                                    <td><x-text-input wire:model="barisUmurAnak" wire:keydown.enter.prevent="tambahBaris" :error="$errors->has('barisUmurAnak')" class="w-full px-1" placeholder="th/bl" /></td>
                                                    <td><x-text-input type="number" wire:model="barisBbl" wire:keydown.enter.prevent="tambahBaris" :error="$errors->has('barisBbl')" class="w-full px-1" placeholder="3000" /></td>
                                                    <td><x-text-input wire:model="barisKeterangan" wire:keydown.enter.prevent="tambahBaris" :error="$errors->has('barisKeterangan')" class="w-full px-2" placeholder="Keterangan tambahan" /></td>
                                                    <td class="ds-td-meta">{{ auth()->user()->myuser_name ?? '-' }}</td>
                                                    <td class="ds-c">
                                                        <x-primary-button type="button" wire:click="tambahBaris" wire:loading.attr="disabled" wire:target="tambahBaris" class="justify-center gap-1 w-full">
                                                            <span wire:loading.remove wire:target="tambahBaris" class="flex items-center gap-1">
                                                                <x-ikon nama="tambah" />
                                                                Tambah
                                                            </span>
                                                            <span wire:loading wire:target="tambahBaris"><x-loading class="w-4 h-4" /></span>
                                                        </x-primary-button>
                                                    </td>
                                                </tr>
                                            @endif

                                            @forelse ($newForm['rows'] ?? [] as $nomor => $baris)
                                                <tr wire:key="ro-row-{{ $nomor }}">
                                                    <td class="ds-c ds-td-meta">{{ $nomor + 1 }}</td>
                                                    <td class="ds-td-strong">{{ ($baris['kehamilan'] ?? '') ?: '-' }}</td>
                                                    <td>{{ ($baris['caraPersalinan'] ?? '') ?: '-' }}</td>
                                                    <td>{{ ($baris['tempat'] ?? '') ?: '-' }}</td>
                                                    <td>{{ ($baris['penolong'] ?? '') ?: '-' }}</td>
                                                    <td>{{ ($baris['komplikasi'] ?? '') ?: '-' }}</td>
                                                    <td class="ds-c">{{ ($baris['jenisKelaminAnak'] ?? '') ?: '-' }}</td>
                                                    <td class="ds-c">{{ ($baris['keadaanAnak'] ?? '') ?: '-' }}</td>
                                                    <td>{{ ($baris['umurAnak'] ?? '') ?: '-' }}</td>
                                                    <td class="ds-c">{{ ($baris['bbl'] ?? '') ?: '-' }}</td>
                                                    <td>{{ ($baris['keterangan'] ?? '') ?: '-' }}</td>
                                                    <td class="ds-td-meta">{{ ($baris['petugas'] ?? '') ?: '-' }}</td>
                                                    <td class="ds-c">
                                                        @if (!$formReadOnly)
                                                            <x-hapus-button :action="'hapusBaris(' . $nomor . ')'" title="Hapus Baris" :message="'Yakin hapus riwayat kehamilan ke-' . ($nomor + 1) . ' dari daftar?'" />
                                                        @else
                                                            <span class="text-muted-soft">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="13" class="ds-c italic text-muted-soft">Belum ada riwayat kehamilan.</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                @if (!$formReadOnly)
                                    <p class="text-xs text-muted-soft">Isi baris paling atas lalu klik <strong>Tambah</strong> (atau tekan Enter). Petugas penambah baris ikut tercatat.</p>
                                @endif
                            </div>
                        </x-border-form>

                        {{-- ══ TTD PETUGAS & KUNCI ══ --}}
                        <x-signature.ttd-petugas :ttd="$newForm['ttd']" :code="$newForm['ttdCode'] ?? ''"
                            :date="$newForm['ttdDate'] ?? ''" :locked="$formReadOnly" sign="ttdSaya" clear="hapusTtd"
                            title="Tanda Tangan Petugas"
                            nameLabel="Petugas (Bidan / Dokter)" dateLabel="Waktu TTD"
                            signLabel="TTD Petugas & Kunci" clearLabel="Batal TTD" />
                        @if (!$formReadOnly)
                            <p class="-mt-2 text-xs text-center text-muted">Menandatangani = mengunci riwayat obstetri ini.</p>
                        @endif
                    </fieldset>

                    {{-- ── DAFTAR ENTRI TERSIMPAN (expandable) ── --}}
                    @endif
                    @unless ($this->diForm())
                    <x-modul-dokumen.tabel-daftar :kolom="['', 'Waktu', 'G-P-A', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center']">
                                    @forelse (collect($entriList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->values()->all() as $entry)
                                        @php
                                            $isFinal = $this->entryIsFinal($entry);
                                            $rowKey = $entry['createdAt'] ?? '';
                                        @endphp
                                        {{-- Semua baris mulai TERTUTUP: daftar dipakai untuk MEMILIH entri, bukan
                                             membacanya. Baris teratas yang terbuka sendiri bikin grid langsung panjang. --}}
                                        <tbody x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                                            <tr @click="open = !open"
                                                class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800 {{ $editingKey && $editingKey === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                                <td class="px-2 py-3 text-center align-middle">
                                                    <svg class="w-4 h-4 mx-auto transition-transform text-muted" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                                    </svg>
                                                </td>
                                                <td class="px-4 py-3 font-semibold align-middle text-ink dark:text-gray-100">
                                                    {{ $rowKey ?: '-' }}
                                                </td>
                                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                                    G{{ ($entry['gravida'] ?? '') ?: '-' }}P{{ ($entry['para'] ?? '') ?: '-' }}A{{ ($entry['abortus'] ?? '') ?: '-' }}
                                                    <span class="ml-1 text-muted-soft">· {{ count($entry['rows'] ?? []) }} kehamilan</span>
                                                </td>
                                                <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                                    <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" />
                                                </td>
                                                <td class="px-4 py-3 text-center align-middle">
                                                    <x-modul-dokumen.status-entri :final="$isFinal" />
                                                </td>
                                                <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                                    <x-modul-dokumen.aksi-entri jalur="ugd" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                                        judulLihat="Lihat detail (read-only) di form atas"
                                                        judulBukaKunci="Buka Kunci Riwayat Obstetri"
                                                        pesanBukaKunci="TTD petugas akan dicabut & entri kembali menjadi Draft — proses TTD diulang dari awal. Lanjutkan?"
                                                        konfirmasiHapus="Yakin hapus entri riwayat obstetri ini?" />
                                                </td>
                                            </tr>

                                            {{-- DETAIL (expand) --}}
                                            <tr x-show="open" x-cloak>
                                                <td colspan="6" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                                    <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Gravida (G)</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['gravida'] ?? '') ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Para (P)</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['para'] ?? '') ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Abortus (A)</dt>
                                                            <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['abortus'] ?? '') ?: '-' }}</dd>
                                                        </div>
                                                        <div>
                                                            <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                                            <dd class="mt-0.5">
                                                                <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" :waktu="$entry['ttdDate'] ?? '-'" gaya="biasa" />
                                                            </dd>
                                                        </div>
                                                        <div class="md:col-span-2">
                                                            <dt class="mb-1 text-xs font-semibold tracking-wide uppercase text-muted-soft">Riwayat Kehamilan / Persalinan Yang Lalu</dt>
                                                            <dd class="mt-0.5">
                                                                @if (!empty($entry['rows']))
                                                                    <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
                                                                        <table class="min-w-full text-sm">
                                                                            <thead class="bg-surface-card dark:bg-gray-800">
                                                                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center">No</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Kehamilan</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Cara Persalinan</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Tempat</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Penolong</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Komplikasi</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">JK</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Keadaan</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Umur</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">BBL</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Keterangan</th>
                                                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Petugas</th>
                                                                                </tr>
                                                                            </thead>
                                                                            <tbody>
                                                                                @foreach ($entry['rows'] as $nomorRiwayat => $barisRiwayat)
                                                                                    <tr class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                                                                        <td class="px-4 py-3 text-center">{{ $nomorRiwayat + 1 }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['kehamilan'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['caraPersalinan'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['tempat'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['penolong'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['komplikasi'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['jenisKelaminAnak'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['keadaanAnak'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['umurAnak'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['bbl'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['keterangan'] ?? '') ?: '-' }}</td>
                                                                                        <td class="px-4 py-3">{{ ($barisRiwayat['petugas'] ?? '') ?: '-' }}</td>
                                                                                    </tr>
                                                                                @endforeach
                                                                            </tbody>
                                                                        </table>
                                                                    </div>
                                                                @else
                                                                    <span class="text-ink dark:text-gray-200">-</span>
                                                                @endif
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

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :formulir="$this->diForm()" :terkunci="$isFormLocked"
                :lihat="$viewOnly"
                :mengedit="$editingKey">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong>.
            </x-modul-dokumen.footer>

        </div>
    </x-modal>
</div>

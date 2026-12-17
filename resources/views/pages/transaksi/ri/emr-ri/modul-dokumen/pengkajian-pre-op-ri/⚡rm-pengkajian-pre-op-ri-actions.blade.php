<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/pengkajian-pre-op-ri/rm-pengkajian-pre-op-ri-actions.blade.php
// Pengkajian Pre Operasi (RM 49) — persiapan pasien & serah-terima ruangan → OK,
// GABUNG dengan Penandaan Lokasi Operasi (Site Marking, SKP 4): perlu penandaan,
// region/sisi/detail lokasi + diagram tubuh (marks).
// Pola: multi-entri (Draft + Lanjutkan Pengisian + TTD + Lihat read-only + tabel expandable),
// disimpan ke datadaftarri_json (jsonKey = pengkajianPreOpRI). Kunci entri stabil = createdAt.
// TTD 3 PIHAK (stamp user login, setTtdRole): Perawat Ruangan + Perawat Kamar Bedah +
// Dokter Operator. Entri otomatis TERKUNCI saat KETIGA TTD terisi (TTD terakhir = finalize);
// TTD bisa menyusul antar user/sesi (tiap TTD langsung tersimpan ke DB).
// bukaKunci() = cabut status final + RESET KETIGA TTD (proses TTD diulang dari awal).

use Livewire\Attributes\On;
use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    protected array $renderAreas = ['modal-pengkajian-pre-op-ri'];

    /** Key penyimpanan di datadaftarri_json */
    private string $jsonKey = 'pengkajianPreOpRI';

    // ── Form entri baru (Pengkajian Pre Operasi keperawatan — RM 49) ──
    public array $newForm = [
        'diagnosaPreOp' => '',
        'rencanaOperasi' => '',
        'dokterOperator' => '',
        'tanggalOperasi' => '',
        'perjanjianPerawatOk' => '',
        'urgensi' => '',
        // Keadaan pra bedah — klasifikasi mengikuti EMR RJ: Tanda Vital / Nutrisi / Darah
        'sistolik' => '',
        'diastolik' => '',
        'nadi' => '',
        'rr' => '',
        'suhu' => '',
        'spo2' => '',
        'gda' => '',
        'bb' => '',
        'tb' => '',
        'imt' => '',
        'hb' => '',
        'golDarah' => '',
        // Persiapan pasien
        // Pre Medikasi / Cairan / Obat — daftar array ala rekonsiliasi obat: {jenis, nama, tglJam}
        'persiapanObatCairan' => [],
        'puasaMulaiJam' => '',
        'sudahDicukur' => false,
        'persiapanDarah' => false,
        'gigiPalsuDilepas' => false,
        'pengosonganKandungKemih' => false,
        'clysma' => false,
        'riwayatPenyakit' => false,
        'riwayatPenyakitKet' => '',
        'lainLain' => '',
        // Persiapan administrasi (sertakan ke OK)
        'adaRekamMedis' => false,
        'adaSuratIjin' => false,
        'adaLab' => false,
        'adaRadiologi' => false,
        'radiologiJenis' => '',
        'adaDiagnostik' => false,
        'diagnostikJenis' => '',
        // Penandaan Lokasi Operasi (Site Marking, SKP 4)
        'perluPenandaan' => 'Ya',
        'alasanTidakPerlu' => '',
        'regionAnatomi' => '',
        'sisi' => '',
        'detailLokasi' => '',
        'metodePenandaan' => 'Spidol permanen - inisial/tanda operator',
        'pasienDilibatkan' => false,
        'marks' => [],
        // TTD 3 pihak (stamp user login) — entri TERKUNCI saat ketiganya terisi
        'ttdPerawatRuangan' => '',
        'ttdPerawatRuanganCode' => '',
        'ttdPerawatRuanganDate' => '',
        'ttdPerawatKamarBedah' => '',
        'ttdPerawatKamarBedahCode' => '',
        'ttdPerawatKamarBedahDate' => '',
        'ttdDokterOperator' => '',
        'ttdDokterOperatorCode' => '',
        'ttdDokterOperatorDate' => '',
    ];

    public array $preOpList = [];

    public array $urgensiOptions = ['Elektif', 'Cito'];

    // ── Opsi Penandaan Lokasi Operasi (Site Marking) ──
    public array $perluOptions = ['Ya', 'Tidak diperlukan'];
    public array $sisiOptions = ['Kiri', 'Kanan', 'Bilateral', 'Garis tengah', 'Multipel level'];
    public array $regionOptions = [
        'Kepala & Leher', 'Mata', 'THT', 'Gigi & Mulut', 'Dada / Thoraks', 'Payudara',
        'Abdomen', 'Punggung / Spinal', 'Panggul', 'Genitalia',
        'Ekstremitas Atas', 'Ekstremitas Bawah', 'Tangan / Jari Tangan', 'Kaki / Jari Kaki', 'Lainnya',
    ];

    // Kunci entri yang sedang diedit (createdAt = kunci stabil, di-set saat entri pertama dibuat).
    // null = sedang membuat entri baru.
    public ?string $editingKey = null;

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    // true = entri terkunci sedang ditampilkan di form dalam mode read-only (lihat saja, tak bisa edit).
    public bool $viewOnly = false;

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-pengkajian-pre-op-ri']);

        if ($this->riHdrNo) {
            $data = $this->findDataRI($this->riHdrNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $disabled;
            }
        }
    }

    /* ===============================
     | OPEN / CLOSE MODAL
     =============================== */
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
        $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled;

        return true;
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, lanjutan draft, atau hanya lihat). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: "rm-pengkajian-pre-op-ri-{$this->riHdrNo}");
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('pengkajian-pre-op-ri-bersih');
        $this->dispatch('close-modal', name: "rm-pengkajian-pre-op-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.diagnosaPreOp' => 'required|string|max:500',
            'newForm.rencanaOperasi' => 'required|string|max:500',
            'newForm.dokterOperator' => 'required|string|max:200',
            'newForm.tanggalOperasi' => 'nullable|string|max:30',
            'newForm.urgensi' => 'required|string',
            'newForm.riwayatPenyakitKet' => 'nullable|string|max:300',
            'newForm.radiologiJenis' => 'nullable|string|max:200',
            'newForm.diagnostikJenis' => 'nullable|string|max:200',
            'newForm.lainLain' => 'nullable|string|max:1000',
            'newForm.perjanjianPerawatOk' => 'nullable|string|max:200',
            'newForm.perluPenandaan' => 'required|string',
            'newForm.alasanTidakPerlu' => 'required_if:newForm.perluPenandaan,Tidak diperlukan|nullable|string|max:500',
            'newForm.regionAnatomi' => 'required_if:newForm.perluPenandaan,Ya|nullable|string|max:100',
            'newForm.sisi' => 'required_if:newForm.perluPenandaan,Ya|nullable|string|max:50',
            'newForm.detailLokasi' => 'nullable|string|max:300',
            'newForm.metodePenandaan' => 'nullable|string|max:300',
        ];
    }

    protected function messages(): array
    {
        return [
            'newForm.diagnosaPreOp.required' => ':attribute wajib diisi.',
            'newForm.diagnosaPreOp.max' => ':attribute maksimal :max karakter.',
            'newForm.rencanaOperasi.required' => ':attribute wajib diisi.',
            'newForm.rencanaOperasi.max' => ':attribute maksimal :max karakter.',
            'newForm.dokterOperator.required' => ':attribute wajib diisi.',
            'newForm.dokterOperator.max' => ':attribute maksimal :max karakter.',
            'newForm.urgensi.required' => ':attribute wajib diisi.',
            'newForm.perluPenandaan.required' => ':attribute wajib diisi.',
            'persiapanJenis.required' => ':attribute wajib diisi.',
            'persiapanNama.required' => ':attribute wajib diisi.',
            'persiapanNama.max' => ':attribute maksimal :max karakter.',
            'persiapanTglJam.required' => ':attribute wajib diisi.',
            'newForm.alasanTidakPerlu.required_if' => ':attribute wajib diisi.',
            'newForm.alasanTidakPerlu.max' => ':attribute maksimal :max karakter.',
            'newForm.regionAnatomi.required_if' => ':attribute wajib diisi.',
            'newForm.regionAnatomi.max' => ':attribute maksimal :max karakter.',
            'newForm.sisi.required_if' => ':attribute wajib diisi.',
            'newForm.sisi.max' => ':attribute maksimal :max karakter.',
            'newForm.tanggalOperasi.max' => ':attribute maksimal :max karakter.',
            'newForm.riwayatPenyakitKet.max' => ':attribute maksimal :max karakter.',
            'newForm.radiologiJenis.max' => ':attribute maksimal :max karakter.',
            'newForm.diagnostikJenis.max' => ':attribute maksimal :max karakter.',
            'newForm.lainLain.max' => ':attribute maksimal :max karakter.',
            'newForm.perjanjianPerawatOk.max' => ':attribute maksimal :max karakter.',
            'newForm.detailLokasi.max' => ':attribute maksimal :max karakter.',
            'newForm.metodePenandaan.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.diagnosaPreOp' => 'Diagnosa pre operasi',
            'newForm.rencanaOperasi' => 'Rencana operasi',
            'newForm.dokterOperator' => 'Dokter operator',
            'newForm.tanggalOperasi' => 'Tanggal operasi',
            'newForm.urgensi' => 'Urgensi operasi',
            'newForm.perjanjianPerawatOk' => 'Perjanjian dgn perawat OK',
            'newForm.perluPenandaan' => 'Penandaan lokasi',
            'newForm.alasanTidakPerlu' => 'Alasan tidak perlu penandaan',
            'newForm.regionAnatomi' => 'Region anatomi',
            'newForm.sisi' => 'Sisi/lateralitas',
            'newForm.riwayatPenyakitKet' => 'Keterangan riwayat penyakit',
            'newForm.radiologiJenis' => 'Jenis pemeriksaan radiologi',
            'newForm.diagnostikJenis' => 'Jenis pemeriksaan diagnostik',
            'newForm.lainLain' => 'Lain-lain',
            'newForm.detailLokasi' => 'Detail lokasi',
            'newForm.metodePenandaan' => 'Metode penandaan',
        ];
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    // Entri dianggap FINAL/terkunci bila flag finalized true; entri lama (tanpa flag) yang sudah
    // ada TTD (nama penanda) dianggap final (kompatibilitas data lama).
    public function entryIsFinal(array $e): bool
    {
        return array_key_exists('finalized', $e)
            ? (bool) $e['finalized']
            : (!empty($e['ttdPerawatRuangan']) && !empty($e['ttdPerawatKamarBedah']) && !empty($e['ttdDokterOperator']));
    }

    // Susun array entri dari state form. $key = createdAt (kunci stabil); $finalized = status kunci.
    private function buildEntry(string $key, bool $finalized): array
    {
        return [
            'diagnosaPreOp' => $this->newForm['diagnosaPreOp'] ?? '',
            'rencanaOperasi' => $this->newForm['rencanaOperasi'] ?? '',
            'dokterOperator' => $this->newForm['dokterOperator'] ?? '',
            'tanggalOperasi' => $this->newForm['tanggalOperasi'] ?? '',
            'perjanjianPerawatOk' => $this->newForm['perjanjianPerawatOk'] ?? '',
            'urgensi' => $this->newForm['urgensi'] ?? '',
            'sistolik' => $this->newForm['sistolik'] ?? '',
            'diastolik' => $this->newForm['diastolik'] ?? '',
            'nadi' => $this->newForm['nadi'] ?? '',
            'rr' => $this->newForm['rr'] ?? '',
            'suhu' => $this->newForm['suhu'] ?? '',
            'spo2' => $this->newForm['spo2'] ?? '',
            'gda' => $this->newForm['gda'] ?? '',
            'bb' => $this->newForm['bb'] ?? '',
            'tb' => $this->newForm['tb'] ?? '',
            'imt' => $this->imtValue(),
            'hb' => $this->newForm['hb'] ?? '',
            'golDarah' => $this->newForm['golDarah'] ?? '',
            'persiapanObatCairan' => array_values($this->newForm['persiapanObatCairan'] ?? []),
            'puasaMulaiJam' => $this->newForm['puasaMulaiJam'] ?? '',
            'sudahDicukur' => (bool) ($this->newForm['sudahDicukur'] ?? false),
            'persiapanDarah' => (bool) ($this->newForm['persiapanDarah'] ?? false),
            'gigiPalsuDilepas' => (bool) ($this->newForm['gigiPalsuDilepas'] ?? false),
            'pengosonganKandungKemih' => (bool) ($this->newForm['pengosonganKandungKemih'] ?? false),
            'clysma' => (bool) ($this->newForm['clysma'] ?? false),
            'riwayatPenyakit' => (bool) ($this->newForm['riwayatPenyakit'] ?? false),
            'riwayatPenyakitKet' => $this->newForm['riwayatPenyakitKet'] ?? '',
            'lainLain' => $this->newForm['lainLain'] ?? '',
            'adaRekamMedis' => (bool) ($this->newForm['adaRekamMedis'] ?? false),
            'adaSuratIjin' => (bool) ($this->newForm['adaSuratIjin'] ?? false),
            'adaLab' => (bool) ($this->newForm['adaLab'] ?? false),
            'adaRadiologi' => (bool) ($this->newForm['adaRadiologi'] ?? false),
            'radiologiJenis' => $this->newForm['radiologiJenis'] ?? '',
            'adaDiagnostik' => (bool) ($this->newForm['adaDiagnostik'] ?? false),
            'diagnostikJenis' => $this->newForm['diagnostikJenis'] ?? '',
            'perluPenandaan' => $this->newForm['perluPenandaan'] ?? 'Ya',
            'alasanTidakPerlu' => $this->newForm['alasanTidakPerlu'] ?? '',
            'regionAnatomi' => $this->newForm['regionAnatomi'] ?? '',
            'sisi' => $this->newForm['sisi'] ?? '',
            'detailLokasi' => $this->newForm['detailLokasi'] ?? '',
            'metodePenandaan' => $this->newForm['metodePenandaan'] ?? '',
            'pasienDilibatkan' => (bool) ($this->newForm['pasienDilibatkan'] ?? false),
            'marks' => ($this->newForm['perluPenandaan'] ?? '') === 'Ya' ? array_values($this->newForm['marks'] ?? []) : [],
            'ttdPerawatRuangan' => $this->newForm['ttdPerawatRuangan'] ?? '',
            'ttdPerawatRuanganCode' => $this->newForm['ttdPerawatRuanganCode'] ?? '',
            'ttdPerawatRuanganDate' => $this->newForm['ttdPerawatRuanganDate'] ?? '',
            'ttdPerawatKamarBedah' => $this->newForm['ttdPerawatKamarBedah'] ?? '',
            'ttdPerawatKamarBedahCode' => $this->newForm['ttdPerawatKamarBedahCode'] ?? '',
            'ttdPerawatKamarBedahDate' => $this->newForm['ttdPerawatKamarBedahDate'] ?? '',
            'ttdDokterOperator' => $this->newForm['ttdDokterOperator'] ?? '',
            'ttdDokterOperatorCode' => $this->newForm['ttdDokterOperatorCode'] ?? '',
            'ttdDokterOperatorDate' => $this->newForm['ttdDokterOperatorDate'] ?? '',
            'createdAt' => $key,
            'finalized' => $finalized,
        ];
    }

    // Cek: minimal inti pengkajian terisi (untuk draft).
    private function adaIntiPreOp(): bool
    {
        return collect(['diagnosaPreOp', 'rencanaOperasi', 'dokterOperator'])
            ->contains(fn($k) => filled($this->newForm[$k] ?? null));
    }

    // Simpan entri (add/update by createdAt) dengan status $finalized. Dipakai draft & kunci.
    // Pre medikasi / cairan / obat SELALU diambil dari DB (bukan dari layar) lalu diubah lewat $ubahRows, supaya
    // baris yang baru ditambahkan petugas lain di lembar yang sama tidak tertimpa.
    private function persistEntry(string $key, bool $finalized, string $logVerb, ?callable $ubahRows = null): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb, $ubahRows) {
            $this->lockRIRow($this->riHdrNo);

            $fresh = $this->findDataRI($this->riHdrNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($fresh[$this->jsonKey]) || !is_array($fresh[$this->jsonKey])) {
                $fresh[$this->jsonKey] = [];
            }

            $list = $fresh[$this->jsonKey];
            $idx = collect($list)->search(fn($it) => ($it['createdAt'] ?? '') === $key);
            if ($idx === false && $this->editingKey) {
                throw new \RuntimeException('Lembar ini sudah dihapus petugas lain, simpan dibatalkan.');
            }
            $tersimpan = $idx === false ? [] : array_values($list[$idx]['persiapanObatCairan'] ?? []);
            $entry['persiapanObatCairan'] = $ubahRows ? $ubahRows($tersimpan) : $tersimpan;
            // Tambah/hapus baris tidak boleh menyentuh TTD: ketiga pihak menandatangani dari layar berbeda.
            if ($ubahRows && $idx !== false) {
                foreach (self::TTD_ROLES as $pihak) {
                    foreach (['', 'Code', 'Date'] as $akhiran) {
                        $kolomTtd = $pihak['field'] . $akhiran;
                        $entry[$kolomTtd] = $list[$idx][$kolomTtd] ?? '';
                        $this->newForm[$kolomTtd] = $entry[$kolomTtd];
                    }
                }
            }
            if ($idx === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$idx] = $entry;
            }
            $fresh[$this->jsonKey] = array_values($list);

            $this->updateJsonRI((int) $this->riHdrNo, $fresh);
            $this->muatDariDokumen($fresh);
            $this->newForm['persiapanObatCairan'] = $entry['persiapanObatCairan'];

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Pengkajian Pre Operasi — ' . ($entry['rencanaOperasi'] ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    /** Baris di kolom entri yang belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        return filled($this->persiapanJenis) || filled($this->persiapanNama);
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa wajib TTD)
     =============================== */
    #[On('simpan-pengkajian-pre-op-ri')]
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
        if (!$this->adaIntiPreOp()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal salah satu: Diagnosa, Rencana Operasi, atau Dokter Operator.');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD 3 PIHAK (Perawat Ruangan / Perawat Kamar Bedah / Dokter Operator)
     | Konsep kunci ala Inform Consent: tiap pihak stamp TTD user login, langsung
     | tersimpan ke DB (bisa menyusul antar user/sesi). Entri otomatis TERKUNCI
     | saat KETIGA TTD terisi (TTD terakhir = finalize).
     =============================== */
    private const TTD_ROLES = [
        'perawatRuangan' => ['field' => 'ttdPerawatRuangan', 'label' => 'Perawat Ruangan'],
        'perawatKamarBedah' => ['field' => 'ttdPerawatKamarBedah', 'label' => 'Perawat Kamar Bedah'],
        'dokterOperator' => ['field' => 'ttdDokterOperator', 'label' => 'Dokter Operator'],
    ];

    private function semuaTtdTerisi(): bool
    {
        return collect(self::TTD_ROLES)->every(fn($r) => filled($this->newForm[$r['field']] ?? null));
    }

    public function setTtdRole(string $role): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Masih ada baris yang diketik tapi belum tersimpan. Tekan Enter di kolom terakhir, atau kosongkan dengan tombol ×.');
            return;
        }
        $info = self::TTD_ROLES[$role] ?? null;
        if (!$info) {
            return;
        }

        // Validasi penuh sebelum TTD (field wajib RM 49 + penandaan lokasi).
        $this->validateWithToast();

        // Stempel TTD = user login.
        $field = $info['field'];
        $this->newForm[$field] = auth()->user()->myuser_name ?? '';
        $this->newForm[$field . 'Code'] = auth()->user()->myuser_code ?? '';
        $this->newForm[$field . 'Date'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $finalized = $this->semuaTtdTerisi();
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, $finalized, 'TTD ' . $info['label'] . ($finalized ? ' + Kunci' : ''));
            if ($finalized) {
                $this->closeModal();
                $this->dispatch('toast', type: 'success', message: 'Ketiga TTD lengkap — pengkajian terkunci.');
            } else {
                $this->editingKey = $key; // lanjut di entri yang sama, TTD lain menyusul
                $this->dispatch('pengkajian-pre-op-ri-bersih'); // sudah tersimpan di DB
                $this->dispatch('toast', type: 'success', message: 'TTD ' . $info['label'] . ' tersimpan. Entri terkunci otomatis setelah ketiga TTD lengkap.');
            }
            $this->incrementVersion('modal-pengkajian-pre-op-ri');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan TTD: ' . $e->getMessage());
        }
    }

    /** Batalkan satu TTD pada form (hanya saat entri masih draft / belum terkunci). */
    public function clearTtdRole(string $role): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $info = self::TTD_ROLES[$role] ?? null;
        if (!$info) {
            return;
        }
        $field = $info['field'];
        $this->newForm[$field] = '';
        $this->newForm[$field . 'Code'] = '';
        $this->newForm[$field . 'Date'] = '';
    }

    /* ===============================
     | BUKA KUNCI — cabut status final + RESET KETIGA TTD.
     | Beda dari modul lain (yang hanya mencabut TTD petugas): kunci form ini =
     | kesepakatan 3 pihak, jadi buka kunci mengulang proses TTD dari awal.
     =============================== */
    public function bukaKunci(string $createdAt): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $list = is_array($fresh[$this->jsonKey] ?? null) ? $fresh[$this->jsonKey] : [];
                $idx = collect($list)->search(fn($it) => ($it['createdAt'] ?? '') === $createdAt);
                if ($idx === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $list[$idx]['finalized'] = false;
                foreach (self::TTD_ROLES as $info) {
                    $list[$idx][$info['field']] = '';
                    $list[$idx][$info['field'] . 'Code'] = '';
                    $list[$idx][$info['field'] . 'Date'] = '';
                }
                $fresh[$this->jsonKey] = array_values($list);

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $pelaku = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci Pengkajian Pre Operasi (' . $createdAt . ') oleh ' . $pelaku . ' — ketiga TTD dicabut', 'MR');
            });

            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }
            $this->incrementVersion('modal-pengkajian-pre-op-ri');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — ketiga TTD dicabut, entri kembali Draft.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TANDA DIAGRAM TUBUH (klik SVG) — Penandaan Lokasi Operasi
     =============================== */
    public array $validViews = [
        'priaFront', 'priaBack', 'wanitaFront', 'wanitaBack',
        'handPalmKiri', 'handPalmKanan', 'handDorsumKiri', 'handDorsumKanan',
        'footPalmKanan', 'footPalmKiri', 'footDorsumKiri', 'footDorsumKanan',
        'headFront', 'headBack', 'headProfileKiri', 'headProfileKanan',
    ];

    public function addMark(string $view, $x, $y): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        if (!in_array($view, $this->validViews, true)) {
            return;
        }
        // koordinat persen (0..100) relatif panel
        $x = max(0, min(100, (float) $x));
        $y = max(0, min(100, (float) $y));
        $this->newForm['marks'][] = ['view' => $view, 'x' => round($x, 2), 'y' => round($y, 2)];
    }

    public function undoMark(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        array_pop($this->newForm['marks']);
    }

    public function clearMarks(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['marks'] = [];
    }

    /* ===============================
     | EDIT / LIHAT / BATAL entri
     =============================== */
    // Muat 1 entri ke formulir (dipakai edit draft & lihat entri terkunci).
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        foreach ($this->newForm as $k => $v) {
            $this->newForm[$k] = $entry[$k] ?? (is_bool($v) ? false : (is_array($v) ? [] : ''));
        }
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-pengkajian-pre-op-ri');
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
        $entry = collect($this->preOpList)->firstWhere('createdAt', $key);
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
        $this->bukaFormulir();
    }

    // Lihat entri terkunci: muat ke formulir dalam mode read-only.
    public function viewEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->preOpList)->firstWhere('createdAt', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }

        $this->viewOnly = true;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri terkunci (hanya lihat).');
        $this->bukaFormulir();
    }

    public function cancelEdit(): void
    {
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-pengkajian-pre-op-ri');
    }

    /* ===============================
     | CETAK (inline stream PDF, by createdAt)
     =============================== */
    public function cetak(string $createdAt)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->preOpList)->firstWhere('createdAt', $createdAt);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Data pengkajian tidak ditemukan.');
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

            // Path gambar TTD ketiga pihak (dari myuser_code masing-masing).
            $ttdPaths = [];
            foreach (['ttdPerawatRuangan', 'ttdPerawatKamarBedah', 'ttdDokterOperator'] as $ttdField) {
                $ttdPaths[$ttdField . 'Path'] = null;
                $code = $entry[$ttdField . 'Code'] ?? null;
                if ($code) {
                    $path = DB::table('users')->where('myuser_code', $code)->value('myuser_ttd_image');
                    if (!empty($path) && file_exists(TtdUser::pathBerkas($path))) {
                        $ttdPaths[$ttdField . 'Path'] = TtdUser::pathBerkas($path);
                    }
                }
            }

            $data = array_merge($pasien, $ttdPaths, [
                'dataRi' => $this->findDataRI($this->riHdrNo) ?: [],
                'form' => $entry,
                'identitasRs' => $identitasRs,
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);

            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.pengkajian-pre-op-ri.cetak-pengkajian-pre-op-ri-print', ['data' => $data])->setPaper('A4');

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak pengkajian pre operasi.');
            return response()->streamDownload(fn() => print $pdf->output(), 'pengkajian-pre-op-ri-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HAPUS entri (final atau draft, by createdAt)
     =============================== */
    public function hapus(string $createdAt): void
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
            DB::transaction(function () use ($createdAt) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $fresh[$this->jsonKey] = collect($fresh[$this->jsonKey] ?? [])
                    ->reject(fn($item) => ($item['createdAt'] ?? '') === $createdAt)
                    ->values()
                    ->toArray();

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Pengkajian Pre Operasi — ' . $createdAt, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            // Jika entri yang dihapus sedang di form, kosongkan form.
            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-pengkajian-pre-op-ri');
            $this->dispatch('toast', type: 'success', message: 'Pengkajian pre operasi berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | IMT — dihitung otomatis dari BB/TB (meniru hitungIMT() EMR RJ)
     =============================== */
    private function imtValue(): string
    {
        $bb = (float) ($this->newForm['bb'] ?? 0);
        $tbM = ((float) ($this->newForm['tb'] ?? 0)) / 100;

        return $bb > 0 && $tbM > 0 ? (string) round($bb / ($tbM * $tbM), 2) : '';
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['newForm.bb', 'newForm.tb'], true)) {
            $this->newForm['imt'] = $this->imtValue();
        }
    }

    // Isi field tanggal/jam dgn waktu sekarang (tombol x-now-button), format dd/mm/yyyy HH:mm:ss.
    public function setNow(string $field): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm[$field] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | PERSIAPAN (Pre Medikasi / Cairan / Obat) — daftar array ala rekonsiliasi obat.
     | Baris masuk ke newForm['persiapanObatCairan'] dan ikut tersimpan saat Simpan entri.
     =============================== */
    public string $persiapanJenis = '';
    public string $persiapanNama = '';
    public string $persiapanTglJam = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->preOpList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }

    public function setPersiapanTglJamNow(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->persiapanTglJam = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function addPersiapan(): bool
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return false;
        }

        // validate() didahulukan supaya field yang kosong tetap ditandai merah.
        $this->validateWithToast(
            [
                'persiapanJenis' => ['required', 'string'],
                'persiapanNama' => ['required', 'string', 'max:200'],
                'persiapanTglJam' => ['required', 'date_format:d/m/Y H:i:s'],
            ],
            [
                'persiapanTglJam.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
            ],
            [
                'persiapanJenis' => 'Jenis',
                'persiapanNama' => 'Nama / Keterangan',
                'persiapanTglJam' => 'Tgl/Jam Pemberian',
            ],
        );

        $barisBaru = [
            'jenis' => $this->persiapanJenis,
            'nama' => $this->persiapanNama,
            'tglJam' => $this->persiapanTglJam,
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            fn(array $rows) => [...$rows, $barisBaru],
            'Tambah ' . $this->persiapanJenis . ' ' . $this->persiapanNama,
            'Pre medikasi / cairan / obat tersimpan.',
        );
        if ($tersimpan) {
            $this->resetPersiapanInput();
        }

        return $tersimpan;
    }

    private function resetPersiapanInput(): void
    {
        $this->persiapanJenis = '';
        $this->persiapanNama = '';
        $this->persiapanTglJam = '';
    }

    public function removePersiapan(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $barisDihapus = array_values($this->newForm['persiapanObatCairan'] ?? [])[$index] ?? null;
        if (!$barisDihapus) {
            return;
        }

        // Dicocokkan lewat ISI baris, bukan nomor urut: petugas lain bisa baru saja mengubah daftarnya.
        $this->simpanPerubahanBaris(
            function (array $rows) use ($barisDihapus) {
                $posisi = array_search($barisDihapus, $rows);
                if ($posisi !== false) {
                    unset($rows[$posisi]);
                }
                return array_values($rows);
            },
            'Hapus ' . ($barisDihapus['jenis'] ?? '') . ' ' . (($barisDihapus['nama'] ?? '') ?: '-'),
            'Pre medikasi / cairan / obat dihapus.',
        );
    }

    /** Tambah/hapus baris langsung tersimpan sebagai draft; isian lain di formulir ikut tersimpan. */
    private function simpanPerubahanBaris(callable $ubahRows, string $logVerb, string $pesan): bool
    {
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, $logVerb, $ubahRows);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan pre medikasi / cairan / obat: ' . $e->getMessage());
            return false;
        }

        $this->editingKey = $key;
        $this->dispatch('pengkajian-pre-op-ri-bersih');
        $this->dispatch('toast', type: 'success', message: $pesan);

        return true;
    }

    /** Tombol × di kotak isian. */
    public function batalPersiapan(): void
    {
        $this->resetPersiapanInput();
        $this->resetValidation();
    }

    /* ===============================
     | RESET
     =============================== */
    private function resetNewForm(): void
    {
        $this->newForm = [
            'diagnosaPreOp' => '',
            'rencanaOperasi' => '',
            'dokterOperator' => '',
            'tanggalOperasi' => '',
            'perjanjianPerawatOk' => '',
            'urgensi' => '',
            'sistolik' => '',
            'diastolik' => '',
            'nadi' => '',
            'rr' => '',
            'suhu' => '',
            'spo2' => '',
            'gda' => '',
            'bb' => '',
            'tb' => '',
            'imt' => '',
            'hb' => '',
            'golDarah' => '',
            'persiapanObatCairan' => [],
            'puasaMulaiJam' => '',
            'sudahDicukur' => false,
            'persiapanDarah' => false,
            'gigiPalsuDilepas' => false,
            'pengosonganKandungKemih' => false,
            'clysma' => false,
            'riwayatPenyakit' => false,
            'riwayatPenyakitKet' => '',
            'lainLain' => '',
            'adaRekamMedis' => false,
            'adaSuratIjin' => false,
            'adaLab' => false,
            'adaRadiologi' => false,
            'radiologiJenis' => '',
            'adaDiagnostik' => false,
            'diagnostikJenis' => '',
            'perluPenandaan' => 'Ya',
            'alasanTidakPerlu' => '',
            'regionAnatomi' => '',
            'sisi' => '',
            'detailLokasi' => '',
            'metodePenandaan' => 'Spidol permanen - inisial/tanda operator',
            'pasienDilibatkan' => false,
            'marks' => [],
            'ttdPerawatRuangan' => '',
            'ttdPerawatRuanganCode' => '',
            'ttdPerawatRuanganDate' => '',
            'ttdPerawatKamarBedah' => '',
            'ttdPerawatKamarBedahCode' => '',
            'ttdPerawatKamarBedahDate' => '',
            'ttdDokterOperator' => '',
            'ttdDokterOperatorCode' => '',
            'ttdDokterOperatorDate' => '',
        ];
        $this->reset(['persiapanJenis', 'persiapanNama', 'persiapanTglJam']);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->preOpList = [];
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline) ══ --}}
    @php $preOpCount = count($preOpList ?? []); @endphp

    <x-modul-dokumen.kartu judul="Pengkajian Pre Operasi"
        :jumlah="$preOpCount"
        satuan="pengkajian"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$riHdrNo || $isFormLocked">
        <x-slot:deskripsi>Persiapan pasien & serah-terima ruangan → OK (RM 49): keadaan pra bedah, persiapan pasien (puasa/cukur/premedikasi), kelengkapan administrasi yang disertakan ke kamar operasi. Tiap entri = 1 pengkajian; simpan draft dulu lalu kunci lewat TTD.</x-slot:deskripsi>

        @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-daftar-tersimpan')

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-pengkajian-pre-op-ri-{{ $riHdrNo ?? 'init' }}" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="rm-pengkajian-pre-op-ri-{{ $riHdrNo ?? 'init' }}" wireKey="rm-pengkajian-pre-op-ri-{{ $riHdrNo ?? 'init' }}-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Pengkajian Pre Operasi', 'saveEvent' => 'simpan-pengkajian-pre-op-ri']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:pengkajian-pre-op-ri-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
            wire:key="{{ $this->renderKey('modal-pengkajian-pre-op-ri', [$riHdrNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Pengkajian Pre Operasi"
                ikon="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"
                jalur="RI" :jumlah="count($preOpList)" :readOnly="$isFormLocked">
                RM 49 — persiapan pasien & serah-terima ruangan → kamar operasi
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="po-ri-display-pasien-{{ $riHdrNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                    <div
                        class="p-6 sm:p-8 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700 space-y-6">

                        @if ($isFormLocked)
                            <x-modul-dokumen.banner jenis="terkunci" />
                        @endif

                        @if ($viewOnly)
                            <x-modul-dokumen.banner jenis="lihat" />
                        @elseif ($editingKey && !$isFormLocked)
                            <x-modul-dokumen.banner jenis="lanjut" />
                        @endif

                        {{-- ── FORM ENTRI ── --}}
                        <fieldset @disabled($formReadOnly) class="min-w-0 space-y-6">

                            @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-data-operasi')
                            @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-keadaan-pra-bedah')
                            @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-persiapan-pasien')
                            @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-persiapan-administrasi')
                            @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-site-marking')
                            @include('pages.transaksi.ri.emr-ri.modul-dokumen.pengkajian-pre-op-ri.rm-pengkajian-pre-op-ri-ttd')

                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :lihat="$viewOnly || $isFormLocked" :mengedit="$editingKey">
                Simpan draft dulu; entri otomatis <strong>terkunci</strong> setelah TTD <strong>Perawat Ruangan + Perawat Kamar Bedah + Dokter Operator</strong> lengkap.
            </x-modul-dokumen.footer>

        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/pasca-anestesi-ri/rm-pasca-anestesi-ri-actions.blade.php
// Monitoring Pasca Anestesi (RR) — PAB 6.1 / RM 55.
// Pola: multi-entri (Draft + Lanjutkan Pengisian + TTD-Kunci + Lihat read-only + tabel expandable),
// disimpan ke datadaftarri_json (key pascaAnestesiRI). Kunci entri stabil = createdAt.
// TTD Petugas RR (setTtd) = FINALIZE/kunci (stempel nama user login), tanpa TTD gambar.

use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Attributes\Computed;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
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
    protected array $renderAreas = ['modal-pasca-anestesi-ri'];

    /** Key penyimpanan di datadaftarri_json */
    private string $jsonKey = 'pascaAnestesiRI';

    // ── Form entri (Monitoring Pasca Anestesi — PAB 6.1 / RM 55) ──
    public array $newForm = [
        'jamMasuk' => '',
        'jamKeluar' => '',
        'keadaanUmum' => '',
        'sistolik' => '',
        'diastolik' => '',
        'nadi' => '',
        'rr' => '',
        'suhu' => '',
        'spo2' => '',
        'gda' => '',
        'jenisAnestesi' => 'Umum',
        'aldrete' => [
            'kesadaran' => '',
            'pernafasan' => '',
            'sirkulasi' => '',
            'aktivitas' => '',
            'warnaKulit' => '',
        ],
        'bromage' => '',
        'skalaNyeri' => '',
        'rekomendasi' => '',
        'keteranganRekomendasi' => '',
        // Observasi lanjutan (pemantauan TTV berkala di RR) — daftar baris {waktu, TTV, catatan}
        'observasi' => [],
        // TTD Perawat RR
        'ttd' => '',
        'ttdCode' => '',
        'ttdDate' => '',
    ];

    // Baris entri sementara untuk tabel Observasi Lanjutan (tersimpan saat Enter di kolom terakhir).
    public array $obsInput = [
        'waktu' => '',
        'sistolik' => '',
        'diastolik' => '',
        'nadi' => '',
        'nafas' => '',
        'suhu' => '',
        'spo2' => '',
        'gda' => '',
        'catatan' => '',
    ];

    public array $pascaList = [];

    // Kunci entri yang sedang diedit (createdAt = kunci stabil). null = membuat entri baru.
    public ?string $editingKey = null;

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    // true = entri terkunci ditampilkan di form dalam mode read-only (lihat saja).
    public bool $viewOnly = false;

    public array $jenisAnestesiOptions = ['Umum', 'Regional / Spinal'];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->pascaList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }
    public array $rekomendasiOptions = ['Kembali ke ruangan rawat inap', 'Pindah ke ICU/HCU', 'Pulang (ODC)', 'Lain-lain'];

    // Aldrete: skor 0–2 per item
    public array $aldreteItems = [
        'kesadaran' => ['label' => 'Kesadaran', 'opsi' => ['2' => 'Sadar penuh', '1' => 'Bangun bila dipanggil', '0' => 'Tidak ada respon']],
        'pernafasan' => ['label' => 'Pernafasan', 'opsi' => ['2' => 'Nafas dalam & batuk bebas', '1' => 'Dangkal / sesak', '0' => 'Apnea / nafas dibantu']],
        'sirkulasi' => ['label' => 'Sirkulasi (TD)', 'opsi' => ['2' => '±20% nilai pra-op', '1' => '±20–50% nilai pra-op', '0' => '>50% nilai pra-op']],
        'aktivitas' => ['label' => 'Aktivitas / Pergerakan', 'opsi' => ['2' => 'Gerak 4 ekstremitas', '1' => 'Gerak 2 ekstremitas', '0' => 'Tidak dapat bergerak']],
        'warnaKulit' => ['label' => 'Warna Kulit / SpO2', 'opsi' => ['2' => 'Merah muda / SpO2 >92% udara kamar', '1' => 'Pucat / perlu O2', '0' => 'Sianosis']],
    ];

    // Bromage Score (anestesi regional/spinal) — sesuai form RS
    public array $bromageOptions = [
        '3' => 'Gerakan penuh tungkai',
        '2' => 'Mampu memfleksikan lutut',
        '1' => 'Tidak mampu memfleksikan pergelangan kaki',
        '0' => 'Tidak mampu menggerakkan tungkai',
    ];

    #[Computed]
    public function totalAldrete(): int
    {
        return collect($this->newForm['aldrete'] ?? [])
            ->filter(fn($nilai) => $nilai !== '' && $nilai !== null)
            ->sum(fn($nilai) => (int) $nilai);
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-pasca-anestesi-ri']);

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
        $this->dispatch('open-modal', name: "rm-pasca-anestesi-ri-{$this->riHdrNo}");
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('pasca-anestesi-ri-bersih');
        $this->dispatch('close-modal', name: "rm-pasca-anestesi-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.jamMasuk' => 'required|string|max:20',
            'newForm.jamKeluar' => 'nullable|string|max:20',
            'newForm.keadaanUmum' => 'nullable|string|max:300',
            'newForm.jenisAnestesi' => 'required|string',
            'newForm.aldrete.kesadaran' => 'required|in:0,1,2',
            'newForm.aldrete.pernafasan' => 'required|in:0,1,2',
            'newForm.aldrete.sirkulasi' => 'required|in:0,1,2',
            'newForm.aldrete.aktivitas' => 'required|in:0,1,2',
            'newForm.aldrete.warnaKulit' => 'required|in:0,1,2',
            'newForm.bromage' => 'required_if:newForm.jenisAnestesi,Regional / Spinal|nullable|in:0,1,2,3',
            'newForm.skalaNyeri' => 'nullable|integer|min:0|max:10',
            'newForm.rekomendasi' => 'required|string',
            'newForm.keteranganRekomendasi' => 'nullable|string|max:300',
        ];
    }

    protected function messages(): array
    {
        return [
            'newForm.jamMasuk.required' => ':attribute wajib diisi.',
            'newForm.jamMasuk.max' => ':attribute maksimal :max.',
            'newForm.jenisAnestesi.required' => ':attribute wajib diisi.',
            'newForm.aldrete.kesadaran.required' => ':attribute wajib diisi.',
            'newForm.aldrete.kesadaran.in' => ':attribute tidak valid.',
            'newForm.aldrete.pernafasan.required' => ':attribute wajib diisi.',
            'newForm.aldrete.pernafasan.in' => ':attribute tidak valid.',
            'newForm.aldrete.sirkulasi.required' => ':attribute wajib diisi.',
            'newForm.aldrete.sirkulasi.in' => ':attribute tidak valid.',
            'newForm.aldrete.aktivitas.required' => ':attribute wajib diisi.',
            'newForm.aldrete.aktivitas.in' => ':attribute tidak valid.',
            'newForm.aldrete.warnaKulit.required' => ':attribute wajib diisi.',
            'newForm.aldrete.warnaKulit.in' => ':attribute tidak valid.',
            'newForm.rekomendasi.required' => ':attribute wajib diisi.',
            'newForm.bromage.required_if' => ':attribute wajib diisi untuk anestesi regional/spinal.',
            'newForm.bromage.in' => ':attribute tidak valid.',
            'newForm.skalaNyeri.integer' => ':attribute harus angka.',
            'newForm.skalaNyeri.max' => ':attribute maksimal :max.',
            'newForm.skalaNyeri.min' => ':attribute minimal :min.',
            'newForm.jamKeluar.max' => ':attribute maksimal :max.',
            'newForm.keadaanUmum.max' => ':attribute maksimal :max.',
            'newForm.keteranganRekomendasi.max' => ':attribute maksimal :max.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.jamMasuk' => 'Jam masuk RR',
            'newForm.jenisAnestesi' => 'Jenis anestesi',
            'newForm.aldrete.kesadaran' => 'Aldrete — Kesadaran',
            'newForm.aldrete.pernafasan' => 'Aldrete — Pernafasan',
            'newForm.aldrete.sirkulasi' => 'Aldrete — Sirkulasi',
            'newForm.aldrete.aktivitas' => 'Aldrete — Aktivitas',
            'newForm.aldrete.warnaKulit' => 'Aldrete — Warna kulit',
            'newForm.bromage' => 'Bromage score',
            'newForm.skalaNyeri' => 'Skala nyeri',
            'newForm.rekomendasi' => 'Rekomendasi',
            'newForm.jamKeluar' => 'Jam keluar RR',
            'newForm.keadaanUmum' => 'Keadaan umum',
            'newForm.keteranganRekomendasi' => 'Keterangan rekomendasi',
        ];
    }

    /* ===============================
     | SET JAM SEKARANG
     =============================== */
    public function setJamMasukSekarang(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['jamMasuk'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    public function setJamKeluarSekarang(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['jamKeluar'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    // Entri dianggap FINAL/terkunci bila flag finalized true; entri lama (tanpa flag) yang sudah
    // ada TTD dianggap final (kompatibilitas data lama).
    public function entryIsFinal(array $e): bool
    {
        return array_key_exists('finalized', $e) ? (bool) $e['finalized'] : !empty($e['ttd']);
    }

    // Susun array entri dari state form. $key = createdAt (kunci stabil); $finalized = status kunci.
    private function buildEntry(string $key, bool $finalized): array
    {
        return [
            'jamMasuk' => $this->newForm['jamMasuk'] ?? '',
            'jamKeluar' => $this->newForm['jamKeluar'] ?? '',
            'keadaanUmum' => $this->newForm['keadaanUmum'] ?? '',
            'sistolik' => $this->newForm['sistolik'] ?? '',
            'diastolik' => $this->newForm['diastolik'] ?? '',
            'nadi' => $this->newForm['nadi'] ?? '',
            'rr' => $this->newForm['rr'] ?? '',
            'suhu' => $this->newForm['suhu'] ?? '',
            'spo2' => $this->newForm['spo2'] ?? '',
            'gda' => $this->newForm['gda'] ?? '',
            'jenisAnestesi' => $this->newForm['jenisAnestesi'] ?? 'Umum',
            'aldrete' => [
                'kesadaran' => $this->newForm['aldrete']['kesadaran'] ?? '',
                'pernafasan' => $this->newForm['aldrete']['pernafasan'] ?? '',
                'sirkulasi' => $this->newForm['aldrete']['sirkulasi'] ?? '',
                'aktivitas' => $this->newForm['aldrete']['aktivitas'] ?? '',
                'warnaKulit' => $this->newForm['aldrete']['warnaKulit'] ?? '',
            ],
            'totalAldrete' => $this->totalAldrete(),
            'bromage' => $this->newForm['bromage'] ?? '',
            'skalaNyeri' => $this->newForm['skalaNyeri'] ?? '',
            'rekomendasi' => $this->newForm['rekomendasi'] ?? '',
            'keteranganRekomendasi' => $this->newForm['keteranganRekomendasi'] ?? '',
            'observasi' => array_values($this->newForm['observasi'] ?? []),
            'ttd' => $this->newForm['ttd'] ?? '',
            'ttdCode' => $this->newForm['ttdCode'] ?? '',
            'ttdDate' => $this->newForm['ttdDate'] ?? '',
            'createdAt' => $key,
            'finalized' => $finalized,
        ];
    }

    // Cek: minimal salah satu data inti terisi (untuk simpan draft yang lebih longgar).
    private function adaIntiPasca(): bool
    {
        if (filled($this->newForm['jamMasuk'] ?? null)) {
            return true;
        }
        if (!empty($this->newForm['observasi'])) {
            return true;
        }
        foreach (($this->newForm['aldrete'] ?? []) as $v) {
            if (filled($v)) {
                return true;
            }
        }
        return collect(['td', 'nadi', 'rr', 'suhu', 'spo2', 'keadaanUmum'])
            ->contains(fn($k) => filled($this->newForm[$k] ?? null));
    }

    // Simpan entri (add/update by createdAt) dengan status $finalized. Dipakai draft & kunci.
    // Baris observasi SELALU diambil dari DB (bukan dari layar) lalu diubah lewat $ubahObservasi, supaya
    // baris yang baru ditambahkan petugas lain di lembar yang sama tidak tertimpa.
    private function persistEntry(string $key, bool $finalized, string $logVerb, ?callable $ubahObservasi = null): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb, $ubahObservasi) {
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
            $observasiTersimpan = $idx === false ? [] : array_values($list[$idx]['observasi'] ?? []);
            $entry['observasi'] = $ubahObservasi ? $ubahObservasi($observasiTersimpan) : $observasiTersimpan;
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
            $this->newForm['observasi'] = $entry['observasi'];

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Monitoring Pasca Anestesi — Aldrete ' . ($entry['totalAldrete'] ?? '-') . '/10 — ' . ($entry['jamMasuk'] ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    /** Baris di kolom entri yang belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        return collect($this->obsInput)->except('waktu')->contains(fn($isian) => filled($isian));
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa wajib TTD)
     =============================== */
    #[On('simpan-pasca-anestesi-ri')]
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
        if (!$this->adaIntiPasca()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal Jam Masuk RR, tanda vital, atau salah satu skor Aldrete.');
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
     | TTD PETUGAS RR = FINALIZE (kunci entri)
     | Validasi penuh → stempel nama user login → kunci entri.
     =============================== */
    public function setTtd(): void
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

        // Stempel TTD petugas = user login.
        $this->newForm['ttd'] = auth()->user()->myuser_name ?? '';
        $this->newForm['ttdCode'] = auth()->user()->myuser_code ?? '';
        $this->newForm['ttdDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Monitoring ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    /** Batalkan TTD pada form (saat draft/edit, sebelum finalize benar-benar tersimpan). */
    public function clearTtd(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['ttd'] = '';
        $this->newForm['ttdCode'] = '';
        $this->newForm['ttdDate'] = '';
    }

    /* ===============================
     | BUKA KUNCI (Gate ri.dokumen.bukaKunci) — cabut TTD petugas RR, entri kembali Draft.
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
                $index = collect($list)->search(fn($item) => ($item['createdAt'] ?? '') === $createdAt);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $list[$index]['finalized'] = false;
                $list[$index]['ttd'] = '';
                $list[$index]['ttdCode'] = '';
                $list[$index]['ttdDate'] = '';
                $fresh[$this->jsonKey] = array_values($list);

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci Monitoring Pasca Anestesi (' . $createdAt . ') oleh ' . $pembukaKunci . ' — TTD petugas dicabut', 'MR');
            });

            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }
            $this->incrementVersion('modal-pasca-anestesi-ri');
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
    // Muat 1 entri ke formulir (dipakai edit draft & lihat entri terkunci).
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        foreach ($this->newForm as $k => $v) {
            if ($k === 'observasi') {
                // Daftar baris (numeric) — muat apa adanya, bukan per-subkey seperti aldrete.
                $this->newForm['observasi'] = array_values($entry['observasi'] ?? []);
            } elseif (is_array($v)) {
                foreach ($v as $sk => $sv) {
                    $this->newForm[$k][$sk] = $entry[$k][$sk] ?? '';
                }
            } else {
                $this->newForm[$k] = $entry[$k] ?? '';
            }
        }
        // Entri lama menyimpan TD gabungan "120/80" — pecah ke sistolik/diastolik.
        if (blank($this->newForm['sistolik']) && blank($this->newForm['diastolik']) && filled($entry['td'] ?? null)) {
            [$tdSistolik, $tdDiastolik] = array_pad(explode('/', (string) $entry['td'], 2), 2, '');
            $this->newForm['sistolik'] = trim($tdSistolik);
            $this->newForm['diastolik'] = trim($tdDiastolik);
        }
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-pasca-anestesi-ri');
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
        $entry = collect($this->pascaList)->firstWhere('createdAt', $key);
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
        $entry = collect($this->pascaList)->firstWhere('createdAt', $key);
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
        $this->incrementVersion('modal-pasca-anestesi-ri');
    }

    /* ===============================
     | CETAK (inline stream PDF, per-entri)
     =============================== */
    public function cetak(string $createdAt)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->pascaList)->firstWhere('createdAt', $createdAt);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Data monitoring tidak ditemukan.');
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

            $ttdPath = null;
            $ttdCode = $entry['ttdCode'] ?? null;
            if ($ttdCode) {
                $path = DB::table('users')->where('myuser_code', $ttdCode)->value('myuser_ttd_image');
                if (!empty($path) && file_exists(TtdUser::pathBerkas($path))) {
                    $ttdPath = TtdUser::pathBerkas($path);
                }
            }

            $data = array_merge($pasien, [
                'dataRi' => $this->findDataRI($this->riHdrNo) ?: [],
                'form' => $entry,
                'identitasRs' => $identitasRs,
                'ttdPath' => $ttdPath,
                'aldreteItems' => $this->aldreteItems,
                'bromageOptions' => $this->bromageOptions,
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);

            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.pasca-anestesi-ri.cetak-pasca-anestesi-ri-print', ['data' => $data])->setPaper('A4');

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak monitoring pasca anestesi.');
            return response()->streamDownload(fn() => print $pdf->output(), 'pasca-anestesi-ri-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HAPUS entri (final atau draft)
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

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Monitoring Pasca Anestesi — ' . $createdAt, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            // Jika entri yang dihapus sedang di form, kosongkan form.
            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-pasca-anestesi-ri');
            $this->dispatch('toast', type: 'success', message: 'Monitoring pasca anestesi berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET
     =============================== */
    private function resetNewForm(): void
    {
        $this->newForm = [
            'jamMasuk' => '',
            'jamKeluar' => '',
            'keadaanUmum' => '',
            'sistolik' => '',
            'diastolik' => '',
            'nadi' => '',
            'rr' => '',
            'suhu' => '',
            'spo2' => '',
            'gda' => '',
            'jenisAnestesi' => 'Umum',
            'aldrete' => [
                'kesadaran' => '',
                'pernafasan' => '',
                'sirkulasi' => '',
                'aktivitas' => '',
                'warnaKulit' => '',
            ],
            'bromage' => '',
            'skalaNyeri' => '',
            'rekomendasi' => '',
            'keteranganRekomendasi' => '',
            'observasi' => [],
            'ttd' => '',
            'ttdCode' => '',
            'ttdDate' => '',
        ];
        $this->resetObsInput();
    }

    /* ===============================
     | OBSERVASI LANJUTAN (TTV berkala di RR)
     | Tiap baris langsung tersimpan sebagai draft saat ditambah / dihapus.
     =============================== */
    private function resetObsInput(): void
    {
        $this->obsInput = [
            'waktu' => '',
            'sistolik' => '',
            'diastolik' => '',
            'nadi' => '',
            'nafas' => '',
            'suhu' => '',
            'spo2' => '',
            'gda' => '',
            'catatan' => '',
        ];
    }

    /** Isi Waktu observasi dengan jam sekarang (tombol jam). */
    public function setObsWaktu(): void
    {
        $this->obsInput['waktu'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahObservasi(): bool
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah observasi.');
            return false;
        }

        $this->validateWithToast(
            [
                'obsInput.waktu' => ['required', 'string', 'date_format:d/m/Y H:i:s'],
                'obsInput.sistolik' => ['nullable', 'numeric', 'min:0'],
                'obsInput.diastolik' => ['nullable', 'numeric', 'min:0'],
                'obsInput.nadi' => ['nullable', 'numeric', 'min:0'],
                'obsInput.nafas' => ['nullable', 'numeric', 'min:0'],
                'obsInput.suhu' => ['nullable', 'numeric', 'min:0'],
                'obsInput.spo2' => ['nullable', 'numeric', 'min:0'],
                'obsInput.gda' => ['nullable', 'numeric', 'min:0'],
                'obsInput.catatan' => ['nullable', 'string', 'max:255'],
            ],
            [
                'obsInput.waktu.required' => ':attribute wajib diisi.',
                'obsInput.waktu.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
                'obsInput.sistolik.numeric' => ':attribute harus berupa angka.',
                'obsInput.sistolik.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.diastolik.numeric' => ':attribute harus berupa angka.',
                'obsInput.diastolik.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.nadi.numeric' => ':attribute harus berupa angka.',
                'obsInput.nadi.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.nafas.numeric' => ':attribute harus berupa angka.',
                'obsInput.nafas.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.suhu.numeric' => ':attribute harus berupa angka.',
                'obsInput.suhu.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.spo2.numeric' => ':attribute harus berupa angka.',
                'obsInput.spo2.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.gda.numeric' => ':attribute harus berupa angka.',
                'obsInput.gda.min' => ':attribute tidak boleh kurang dari 0.',
                'obsInput.catatan.max' => ':attribute maksimal :max karakter.',
            ],
            [
                'obsInput.waktu' => 'Waktu',
                'obsInput.sistolik' => 'Sistolik',
                'obsInput.diastolik' => 'Diastolik',
                'obsInput.nadi' => 'Nadi',
                'obsInput.nafas' => 'Nafas',
                'obsInput.suhu' => 'Suhu',
                'obsInput.spo2' => 'SpO2',
                'obsInput.gda' => 'GDA',
                'obsInput.catatan' => 'Catatan',
            ],
        );

        // Waktu saja belum berarti ada hasil pemantauan — jangan sampai baris kosong ikut tersimpan.
        if (!$this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal satu nilai tanda vital atau catatan.');
            return false;
        }

        $barisBaru = [
            ...array_map(fn($isian) => trim((string) $isian), $this->obsInput),
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanObservasi(
            fn(array $observasi) => [...$observasi, $barisBaru],
            'Tambah observasi ' . $barisBaru['waktu'],
            'Observasi tersimpan.',
        );
        if ($tersimpan) {
            $this->resetObsInput();
        }

        return $tersimpan;
    }

    /** Hapus satu baris observasi berkala — langsung tersimpan. */
    public function hapusObservasi(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $barisDihapus = $this->newForm['observasi'][$index] ?? null;
        if (!$barisDihapus) {
            return;
        }

        // Dicocokkan lewat ISI baris, bukan nomor urut: petugas lain bisa baru saja mengubah daftarnya.
        $this->simpanPerubahanObservasi(
            function (array $observasi) use ($barisDihapus) {
                $posisi = array_search($barisDihapus, $observasi);
                if ($posisi !== false) {
                    unset($observasi[$posisi]);
                }
                return array_values($observasi);
            },
            'Hapus observasi ' . (($barisDihapus['waktu'] ?? '') ?: '-'),
            'Observasi dihapus.',
        );
    }

    /** Tambah/hapus baris langsung tersimpan sebagai draft; isian lain di formulir ikut tersimpan. */
    private function simpanPerubahanObservasi(callable $ubahObservasi, string $logVerb, string $pesan): bool
    {
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, $logVerb, $ubahObservasi);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan observasi: ' . $e->getMessage());
            return false;
        }

        $this->editingKey = $key;
        $this->dispatch('pasca-anestesi-ri-bersih');
        $this->dispatch('toast', type: 'success', message: $pesan);

        return true;
    }

    /** Tombol × di kotak isian. */
    public function batalObservasi(): void
    {
        $this->resetObsInput();
        $this->resetValidation();
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->pascaList = [];
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline) ══ --}}
    @php $paCount = count($pascaList ?? []); @endphp

    <x-modul-dokumen.kartu judul="Monitoring Pasca Anestesi — Ruang Pemulihan"
        :jumlah="$paCount"
        satuan="catatan"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$riHdrNo || $isFormLocked">
        <x-slot:deskripsi>Pemulihan di Recovery Room (PAB 6.1 / RM 55): skor <span class="font-medium">Aldrete</span> (anestesi umum) &amp; <span class="font-medium">Bromage</span> (regional/spinal), skala nyeri, rekomendasi pemindahan pasien. Tiap entri = 1 catatan pemantauan.</x-slot:deskripsi>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Jam Masuk', 'Aldrete', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center']">
                        @forelse (collect($pascaList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entry)
                            @php
                                $isFinal = $this->entryIsFinal($entry);
                                $rowKey = $entry['createdAt'] ?? '';
                            @endphp
                            {{-- Semua baris mulai TERTUTUP: daftar dipakai untuk MEMILIH entri, bukan
                                 membacanya. Baris teratas yang terbuka sendiri bikin grid langsung panjang. --}}
                            <tbody wire:key="pasca-anestesi-ri-entri-{{ $rowKey ?: $loop->index }}" x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                                <tr @click="open = !open"
                                    class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800 {{ $editingKey && $editingKey === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                    <td class="px-2 py-3 text-center align-middle">
                                        <svg class="w-4 h-4 mx-auto transition-transform text-muted" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </td>
                                    <td class="px-4 py-3 font-semibold align-middle text-ink dark:text-gray-100">
                                        {{ $entry['jamMasuk'] ?: ($rowKey ?: '-') }}
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        {{ $entry['totalAldrete'] ?? '-' }}/10
                                        @if (($entry['jenisAnestesi'] ?? '') === 'Regional / Spinal')
                                            <span class="text-sm text-muted-soft">· Bromage {{ $entry['bromage'] ?? '-' }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle">
                                        <x-modul-dokumen.status-entri :final="$isFinal" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                        <x-modul-dokumen.aksi-entri jalur="ri" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                            judulLihat="Lihat detail (read-only)"
                                            judulBukaKunci="Buka Kunci Monitoring Pasca Anestesi"
                                            pesanBukaKunci="TTD petugas RR akan dicabut & entri kembali menjadi Draft — proses TTD diulang dari awal. Lanjutkan?"
                                            konfirmasiHapus="Yakin hapus monitoring ini?" />
                                    </td>
                                </tr>

                                {{-- DETAIL (expand) --}}
                                <tr x-show="open" x-cloak>
                                    <td colspan="6" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                        <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jam Masuk RR</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['jamMasuk'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jam Keluar RR</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['jamKeluar'] ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Keadaan Umum</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['keadaanUmum'] ?: '-' }}</dd>
                                            </div>
                                            @php $adaTtvMasuk = filled($entry['sistolik'] ?? '') || filled($entry['diastolik'] ?? '') || filled($entry['nadi'] ?? '') || filled($entry['rr'] ?? '') || filled($entry['suhu'] ?? '') || filled($entry['spo2'] ?? '') || filled($entry['gda'] ?? '') || filled($entry['td'] ?? ''); @endphp
                                            @if ($adaTtvMasuk)
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tekanan Darah</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ filled($entry['sistolik'] ?? '') || filled($entry['diastolik'] ?? '') ? ($entry['sistolik'] ?? '-') . '/' . ($entry['diastolik'] ?? '-') . ' mmHg' : (($entry['td'] ?? '') ?: '-') }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Nadi (x/mnt)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['nadi'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">RR (x/mnt)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['rr'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Suhu (°C)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['suhu'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">SpO2 (%)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['spo2'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">GDA (mg/dL)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['gda'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            @endif
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jenis Anestesi</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['jenisAnestesi'] ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Total Aldrete</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['totalAldrete'] ?? '-' }}/10</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Aldrete — Kesadaran</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['aldrete']['kesadaran'] ?? '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Aldrete — Pernafasan</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['aldrete']['pernafasan'] ?? '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Aldrete — Sirkulasi</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['aldrete']['sirkulasi'] ?? '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Aldrete — Aktivitas</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['aldrete']['aktivitas'] ?? '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Aldrete — Warna Kulit</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['aldrete']['warnaKulit'] ?? '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Bromage Score</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['bromage'] !== '' && $entry['bromage'] !== null ? $entry['bromage'] : '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Skala Nyeri</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['skalaNyeri'] !== '' && $entry['skalaNyeri'] !== null ? $entry['skalaNyeri'] : '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Rekomendasi</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['rekomendasi'] ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Keterangan Rekomendasi</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['keteranganRekomendasi'] ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Observasi Lanjutan (pemantauan berkala)</dt>
                                                <dd class="mt-1">
                                                    @php $obsDetail = $entry['observasi'] ?? []; @endphp
                                                    @if (empty($obsDetail))
                                                        <span class="text-muted-soft">-</span>
                                                    @else
                                                        <div class="overflow-x-auto rounded-2xl">
                                                            <table class="ds-table">
                                                                <thead>
                                                                    <tr>
                                                                        <th class="ds-c w-10">No</th>
                                                                        <th class="w-48">Waktu &amp; Petugas</th>
                                                                        <th>Tanda Vital</th>
                                                                        <th>Catatan</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    @foreach ($obsDetail as $nomorBaris => $barisDetail)
                                                                        <tr>
                                                                            <td class="ds-c ds-td-meta">{{ $nomorBaris + 1 }}</td>
                                                                            <td>
                                                                                <div class="ds-td-strong !text-base">{{ ($barisDetail['waktu'] ?? '') ?: '-' }}</div>
                                                                                @if (!empty($barisDetail['petugas']))
                                                                                    <div class="ds-td-meta !text-sm">{{ $barisDetail['petugas'] }}</div>
                                                                                @endif
                                                                            </td>
                                                                            <td>
                                                                                <x-modul-dokumen.nilai-berlabel :isi="[
                                                                                    'TD' => [filled($barisDetail['sistolik'] ?? '') || filled($barisDetail['diastolik'] ?? '') ? (($barisDetail['sistolik'] ?? '') ?: '-') . '/' . (($barisDetail['diastolik'] ?? '') ?: '-') : '', 'mmHg'],
                                                                                    'Nadi' => [$barisDetail['nadi'] ?? '', 'x/mnt'],
                                                                                    'Nafas' => [$barisDetail['nafas'] ?? '', 'x/mnt'],
                                                                                    'Suhu' => [$barisDetail['suhu'] ?? '', '°C'],
                                                                                    'SpO2' => [$barisDetail['spo2'] ?? '', '%'],
                                                                                    'GDA' => [$barisDetail['gda'] ?? '', 'mg/dL'],
                                                                                ]" />
                                                                            </td>
                                                                            <td class="!text-base">{{ ($barisDetail['catatan'] ?? '') ?: '-' }}</td>
                                                                        </tr>
                                                                    @endforeach
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    @endif
                                                </dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                                <dd class="mt-0.5">
                                                    <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" :waktu="$entry['ttdDate'] ?? '-'" gaya="biasa" />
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

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-pasca-anestesi-ri-{{ $riHdrNo ?? 'init' }}" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="rm-pasca-anestesi-ri-{{ $riHdrNo ?? 'init' }}" wireKey="rm-pasca-anestesi-ri-{{ $riHdrNo ?? 'init' }}-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Monitoring Pasca Anestesi — Ruang Pemulihan', 'saveEvent' => 'simpan-pasca-anestesi-ri']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:pasca-anestesi-ri-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
            wire:key="{{ $this->renderKey('modal-pasca-anestesi-ri', [$riHdrNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Monitoring Pasca Anestesi"
                ikon="M3 12h4l2 5 4-10 2 5h6"
                jalur="RI" :jumlah="count($pascaList)" :readOnly="$isFormLocked">
                PAB 6.1 / RM 55 — Aldrete &amp; Bromage di Recovery Room · tiap entri = 1 catatan
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="pa-ri-display-pasien-{{ $riHdrNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                    @if ($isFormLocked)
                        <div class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Mode tampilan saja (read-only) — pasien sudah pulang / EMR terkunci.
                        </div>
                    @endif

                    @if ($viewOnly)
                        <x-modul-dokumen.banner jenis="lihat" />
                    @elseif ($editingKey && !$isFormLocked)
                        <div class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium border rounded-lg text-brand-green bg-brand-lime/10 border-brand-lime/40 dark:text-brand-lime dark:bg-brand-lime/5">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                            </svg>
                            Sedang melanjutkan entri <strong>{{ $editingKey }}</strong> — <strong>Simpan Perubahan</strong> menyimpan ke entri ini. Setelah tersimpan, modal ditutup.
                        </div>
                    @endif

                    {{-- ── FORM ENTRI (1 catatan pemantauan) ── --}}
                    <fieldset @disabled($formReadOnly)
                        class="min-w-0 p-6 space-y-6 bg-canvas border border-hairline shadow-sm sm:p-8 rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                        {{-- ══ JAM & KEADAAN ══ --}}
                        <section class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <x-input-label value="Jam Masuk RR *" class="mb-1" />
                                <div class="flex items-center gap-2">
                                    <x-text-input wire:model.live="newForm.jamMasuk" placeholder="dd/mm/yyyy HH:mm:ss"
                                        :error="$errors->has('newForm.jamMasuk')" class="w-full" />
                                    @if (!$formReadOnly)
                                        <x-now-button wire:click="setJamMasukSekarang" />
                                    @endif
                                </div>
                                <x-input-error :messages="$errors->get('newForm.jamMasuk')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Jam Keluar RR" class="mb-1" />
                                <div class="flex items-center gap-2">
                                    <x-text-input wire:model.live="newForm.jamKeluar" :error="$errors->has('newForm.jamKeluar')"
                                        placeholder="dd/mm/yyyy HH:mm:ss" class="w-full" />
                                    @if (!$formReadOnly)
                                        <x-now-button wire:click="setJamKeluarSekarang" />
                                    @endif
                                </div>
                            </div>
                        </section>

                        <section>
                            <x-input-label value="Keadaan Umum" class="mb-1" />
                            <x-text-input wire:model.live="newForm.keadaanUmum" :error="$errors->has('newForm.keadaanUmum')"
                                placeholder="cth: Sadar penuh, nafas spontan adekuat" class="w-full" />
                        </section>

                        {{-- ══ OBSERVASI LANJUTAN — pemantauan TTV berkala di RR (contek Observasi Lanjutan) ══ --}}
                        <section class="pt-6 border-t border-hairline dark:border-gray-700">
                            <h3 class="mb-1 text-base font-semibold text-ink dark:text-gray-200">Observasi Lanjutan (pemantauan berkala)</h3>
                            <p class="mb-3 text-sm text-muted dark:text-gray-400">Rekam tanda vital berkala selama di Recovery Room (mis. tiap 15 menit). Tiap baris langsung tersimpan.</p>

                            @unless ($formReadOnly)
                                <x-modul-dokumen.kotak-entri simpan="tambahObservasi" batal="batalObservasi" wire:key="pasca-anestesi-baris-entri"
                                    class="mb-3 grid-cols-2 sm:grid-cols-4 min-[1360px]:grid-cols-[14.5rem_auto_repeat(5,5.5rem)_minmax(0,1fr)_auto]">
                                    <div class="col-span-2 min-[1360px]:col-span-1">
                                        <x-input-label value="Waktu" required />
                                        <div class="flex gap-1 mt-1">
                                            <x-text-input wire:model="obsInput.waktu" x-on:keydown.enter="if (!$el.value.trim()) $wire.setObsWaktu()" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('obsInput.waktu')" class="w-full !px-2" />
                                            <x-now-button wire:click="setObsWaktu" x-on:click="fokus(1)" class="!p-2 shrink-0" />
                                        </div>
                                        <x-input-error :messages="$errors->get('obsInput.waktu')" class="mt-1" />
                                    </div>
                                    <div>
                                        <x-input-label value="TD (mmHg)" />
                                        <div class="flex items-center gap-1 mt-1">
                                            <x-text-input type="number" wire:model="obsInput.sistolik" :error="$errors->has('obsInput.sistolik')" class="w-full !px-2 min-[1360px]:w-[5.5rem]" placeholder="120" />
                                            <span class="text-muted-soft">/</span>
                                            <x-text-input type="number" wire:model="obsInput.diastolik" :error="$errors->has('obsInput.diastolik')" class="w-full !px-2 min-[1360px]:w-[5.5rem]" placeholder="80" />
                                        </div>
                                    </div>
                                    <div>
                                        <x-input-label value="Nadi (x/mnt)" class="whitespace-nowrap" />
                                        <x-text-input type="number" wire:model="obsInput.nadi" :error="$errors->has('obsInput.nadi')" class="w-full mt-1 !px-2" />
                                    </div>
                                    <div>
                                        <x-input-label value="Nafas (x/mnt)" class="whitespace-nowrap" />
                                        <x-text-input type="number" wire:model="obsInput.nafas" :error="$errors->has('obsInput.nafas')" class="w-full mt-1 !px-2" />
                                    </div>
                                    <div>
                                        <x-input-label value="Suhu (°C)" class="whitespace-nowrap" />
                                        <x-text-input type="number" step="0.1" wire:model="obsInput.suhu" :error="$errors->has('obsInput.suhu')" class="w-full mt-1 !px-2" />
                                    </div>
                                    <div>
                                        <x-input-label value="SpO2 (%)" class="whitespace-nowrap" />
                                        <x-text-input type="number" wire:model="obsInput.spo2" :error="$errors->has('obsInput.spo2')" class="w-full mt-1 !px-2" />
                                    </div>
                                    <div>
                                        <x-input-label value="GDA (mg/dL)" class="whitespace-nowrap" />
                                        <x-text-input type="number" step="0.1" wire:model="obsInput.gda" :error="$errors->has('obsInput.gda')" class="w-full mt-1 !px-2" />
                                    </div>
                                    <div class="col-span-2 min-[1360px]:col-span-1">
                                        <x-input-label value="Catatan" />
                                        <x-text-input wire:model="obsInput.catatan" :error="$errors->has('obsInput.catatan')" class="w-full mt-1 !px-2" placeholder="opsional" />
                                    </div>
                                    <x-slot:petunjuk>
                                        <strong>Enter</strong> = pindah kolom (di Waktu yang kosong: isi waktu sekarang). <strong>Enter</strong> di kolom Catatan = langsung tersimpan beserta nama petugasnya.
                                    </x-slot:petunjuk>
                                </x-modul-dokumen.kotak-entri>
                            @endunless

                            @php $obsRows = $newForm['observasi'] ?? []; @endphp
                            <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                                <table class="ds-table ds-table-entri min-w-[900px]">
                                    <thead>
                                        <tr>
                                            <th class="ds-c w-10">No</th>
                                            <th class="w-48">Waktu &amp; Petugas</th>
                                            <th>Tanda Vital</th>
                                            <th>Catatan</th>
                                            @unless ($formReadOnly)<th class="ds-c w-24">Aksi</th>@endunless
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($obsRows as $nomor => $baris)
                                            <tr wire:key="obs-{{ $nomor }}-{{ $baris['waktu'] ?? '' }}">
                                                <td class="ds-c ds-td-meta">{{ $nomor + 1 }}</td>
                                                <td>
                                                    <div class="ds-td-strong !text-base">{{ ($baris['waktu'] ?? '') ?: '-' }}</div>
                                                    @if (!empty($baris['petugas']))
                                                        <div class="ds-td-meta !text-sm">{{ $baris['petugas'] }}</div>
                                                    @endif
                                                </td>
                                                <td>
                                                    <x-modul-dokumen.nilai-berlabel :isi="[
                                                        'TD' => [filled($baris['sistolik'] ?? '') || filled($baris['diastolik'] ?? '') ? (($baris['sistolik'] ?? '') ?: '-') . '/' . (($baris['diastolik'] ?? '') ?: '-') : '', 'mmHg'],
                                                        'Nadi' => [$baris['nadi'] ?? '', 'x/mnt'],
                                                        'Nafas' => [$baris['nafas'] ?? '', 'x/mnt'],
                                                        'Suhu' => [$baris['suhu'] ?? '', '°C'],
                                                        'SpO2' => [$baris['spo2'] ?? '', '%'],
                                                        'GDA' => [$baris['gda'] ?? '', 'mg/dL'],
                                                    ]" />
                                                </td>
                                                <td class="!text-base">{{ ($baris['catatan'] ?? '') ?: '-' }}</td>
                                                @unless ($formReadOnly)
                                                    <td class="ds-c">
                                                        <x-hapus-button :action="'hapusObservasi(' . $nomor . ')'" title="Hapus Baris" :message="'Yakin hapus observasi ' . (($baris['waktu'] ?? '') ?: 'ini') . '? Baris langsung terhapus dari lembar tersimpan.'" />
                                                    </td>
                                                @endunless
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="{{ $formReadOnly ? 4 : 5 }}" class="ds-c italic text-muted-soft">Belum ada observasi berkala.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </section>

                        {{-- ══ JENIS ANESTESI ══ --}}
                        <section class="pt-6 space-y-3 border-t border-hairline dark:border-gray-700">
                            <x-input-label value="Jenis Anestesi *" class="mb-1" />
                            <div class="flex flex-wrap gap-2">
                                @foreach ($jenisAnestesiOptions as $opt)
                                    <x-radio-button :label="$opt" :value="$opt" name="jenisAnestesi"
                                        wire:model.live="newForm.jenisAnestesi" />
                                @endforeach
                            </div>
                            <x-input-error :messages="$errors->get('newForm.jenisAnestesi')" class="mt-1" />
                        </section>

                        {{-- ══ ALDRETE SCORE ══ --}}
                        <section class="pt-6 space-y-3 border-t border-hairline dark:border-gray-700">
                            <div class="flex items-center justify-between">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-200">Aldrete Score</h3>
                                <span
                                    class="px-3 py-1 text-base font-bold rounded-lg {{ $this->totalAldrete >= 8 ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' }}">
                                    Total: {{ $this->totalAldrete }}/10
                                </span>
                            </div>
                            <div class="space-y-4">
                                @foreach ($aldreteItems as $key => $item)
                                    <div>
                                        <x-input-label :value="$item['label'] . ' *'" class="mb-1" />
                                        <div class="flex flex-wrap gap-2">
                                            @foreach ($item['opsi'] as $skor => $teks)
                                                <x-radio-button :label="$skor . ' — ' . $teks" :value="$skor"
                                                    name="aldrete_{{ $key }}"
                                                    wire:model.live="newForm.aldrete.{{ $key }}" />
                                            @endforeach
                                        </div>
                                        <x-input-error :messages="$errors->get('newForm.aldrete.' . $key)" class="mt-1" />
                                    </div>
                                @endforeach
                            </div>
                            <p class="text-sm text-muted-soft dark:text-gray-500">
                                Kriteria: total Aldrete ≥ 8 → boleh pindah ke ruangan rawat inap (anestesi umum).
                            </p>
                        </section>

                        {{-- ══ BROMAGE SCORE (regional/spinal) ══ --}}
                        @if (($newForm['jenisAnestesi'] ?? '') === 'Regional / Spinal')
                            <section class="pt-6 space-y-3 border-t border-hairline dark:border-gray-700">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-200">Bromage Score
                                    (regional/spinal)</h3>
                                <div class="flex flex-col gap-2">
                                    @foreach ($bromageOptions as $skor => $teks)
                                        <x-radio-button :label="$skor . ' — ' . $teks" :value="$skor" name="bromage"
                                            wire:model.live="newForm.bromage" />
                                    @endforeach
                                </div>
                                <x-input-error :messages="$errors->get('newForm.bromage')" class="mt-1" />
                                <p class="text-sm text-muted-soft dark:text-gray-500">
                                    Kriteria pemindahan pasien regional mengikuti pemulihan blok motorik (Bromage) sesuai
                                    kebijakan RS.
                                </p>
                            </section>
                        @endif

                        {{-- ══ SKALA NYERI & REKOMENDASI ══ --}}
                        <section class="pt-6 space-y-4 border-t border-hairline dark:border-gray-700">
                            <div class="max-w-xs">
                                <x-input-label value="Skala Nyeri (0–10)" class="mb-1" />
                                <x-text-input type="number" wire:model.live="newForm.skalaNyeri" :error="$errors->has('newForm.skalaNyeri')"
                                    class="w-full" />
                                <x-input-error :messages="$errors->get('newForm.skalaNyeri')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Rekomendasi *" class="mb-1" />
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($rekomendasiOptions as $opt)
                                        <x-radio-button :label="$opt" :value="$opt" name="rekomendasi"
                                            wire:model.live="newForm.rekomendasi" />
                                    @endforeach
                                </div>
                                <x-input-error :messages="$errors->get('newForm.rekomendasi')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Keterangan Rekomendasi" class="mb-1" />
                                <x-text-input wire:model.live="newForm.keteranganRekomendasi" :error="$errors->has('newForm.keteranganRekomendasi')"
                                    class="w-full" />
                            </div>
                        </section>

                        {{-- ══ TTD PETUGAS RR & KUNCI ══ --}}
                        <x-signature.ttd-petugas :ttd="$newForm['ttd']" :code="$newForm['ttdCode'] ?? ''"
                            :date="$newForm['ttdDate'] ?? ''" :locked="$formReadOnly" sign="setTtd" clear="clearTtd"
                            title="Tanda Tangan Petugas Recovery Room"
                            nameLabel="Petugas (Perawat RR)" dateLabel="Waktu TTD"
                            signLabel="TTD Petugas & Kunci" clearLabel="Batal TTD" />
                        @if (!$formReadOnly)
                            <p class="-mt-2 text-xs text-center text-muted">Menandatangani = mengunci monitoring ini.</p>
                        @endif
                    </fieldset>

                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :lihat="$viewOnly || $isFormLocked" :mengedit="$editingKey">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong>.
            </x-modul-dokumen.footer>

        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

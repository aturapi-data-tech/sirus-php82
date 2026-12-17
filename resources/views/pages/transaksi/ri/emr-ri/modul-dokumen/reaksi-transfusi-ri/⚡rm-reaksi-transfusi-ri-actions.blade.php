<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/reaksi-transfusi-ri/rm-reaksi-transfusi-ri-actions.blade.php
//
// LAPORAN REAKSI TRANSFUSI DARAH (RI) — RM-06.04, blade cetak DIPAKAI BERSAMA UGD & RI.
// Multi-entri: satu laporan per kantong darah. TTD petugas = aksi TERAKHIR yang sekaligus MENGUNCI entri.
// Dicetak lalu dikembalikan ke Bank Darah (beserta kantongnya bila terjadi reaksi).

use Livewire\Attributes\On;
use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Options\ReaksiTransfusiOptions;
use App\Support\TtdUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    /** IRISAN dokumen: cabang `reaksiTransfusiRI` + isian awal formulir. */
    public array $daftarReaksiTransfusi = [];
    public string $unitPasien = '';
    public string $diagnosaPasien = '';
    /** Kantong darah yang sudah dicatat di Obat, Cairan & Darah — bisa dipilih supaya tidak diketik ulang. */
    public array $kantongTercatat = [];

    public array $form = [];
    public ?string $editingKey = null; // id entri yang sedang diedit; null = entri baru

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;
    public bool $viewOnly = false; // entri terkunci ditampilkan read-only

    /** Isian baris produk darah 12 jam sebelumnya (x-modul-dokumen.kotak-entri). */
    public array $formEntryRiwayat = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-reaksi-transfusi-ri'];

    public array $jenisDarahOptions = ReaksiTransfusiOptions::JENIS_DARAH;
    public array $daftarPeriksaOptions = ReaksiTransfusiOptions::DAFTAR_PERIKSA;
    public array $gejalaOptions = ReaksiTransfusiOptions::GEJALA;
    public array $waktuTandaVitalOptions = ReaksiTransfusiOptions::WAKTU_TANDA_VITAL;

    /* ===============================
     | MOUNT / OPEN / CLOSE
     =============================== */
    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-reaksi-transfusi-ri']);

        $this->form = $this->defaultForm();
        $this->formEntryRiwayat = ReaksiTransfusiOptions::barisRiwayatKosong();

        if ($this->riHdrNo) {
            $data = $this->findDataRI($this->riHdrNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->regNo = $data['regNo'] ?? null;
                $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $disabled;
            }
        }
    }

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarReaksiTransfusi = $data['reaksiTransfusiRI'] ?? [];
        $this->unitPasien = trim((string) (($data['roomDesc'] ?? '') ?: ($data['bangsalDesc'] ?? '')));
        $this->diagnosaPasien = trim((string) data_get($data, 'pengkajianAwalPasienRawatInap.bagian1DataUmum.diagnosaMasuk', ''));
        $this->kantongTercatat = collect(data_get($data, 'observasi.obatDanCairan.pemberianObatDanCairan', []))
            ->filter(fn($pemberian) => ($pemberian['jenisPemberian'] ?? '') === 'DARAH')
            ->map(fn($pemberian) => [
                'nomorKantong' => (string) ($pemberian['nomorKantong'] ?? ''),
                'jenisDarah' => (string) ($pemberian['namaObatAtauJenisCairan'] ?? ''),
                'mulaiTransfusi' => (string) ($pemberian['waktuPemberian'] ?? ''),
                'volume' => (string) ($pemberian['volumeDarah'] ?? ''),
            ])
            ->values()
            ->all();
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
        $this->regNo = $data['regNo'] ?? $this->regNo;
        $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled;

        return true;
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
        $this->form['tglLaporan'] = $this->waktuSekarang();
        $this->form['bangsalUnit'] = $this->unitPasien;
        $this->form['diagnosaKlinis'] = $this->diagnosaPasien;
        $this->bukaFormulir();
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, lanjutan draft, atau hanya lihat). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: "rm-reaksi-transfusi-ri-{$this->riHdrNo}");
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('reaksi-transfusi-ri-bersih');
        $this->dispatch('close-modal', name: "rm-reaksi-transfusi-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | BENTUK FORM
     =============================== */
    private function waktuSekarang(string $format = 'd/m/Y H:i:s'): string
    {
        return Carbon::now(config('app.timezone'))->format($format);
    }

    private function defaultForm(): array
    {
        $tandaVitalKosong = ['jam' => '', 'suhu' => '', 'frekuensiNafas' => '', 'nadi' => ''];

        return [
            'tglLaporan' => '',
            'bangsalUnit' => '',
            'diagnosaKlinis' => '',
            'jenisDarah' => '',
            'mulaiTransfusi' => '',
            'selesaiTransfusi' => '',
            'nomorKantong' => '',
            'volumeDitransfusikan' => '',
            'daftarPeriksa' => array_fill_keys(array_keys(ReaksiTransfusiOptions::DAFTAR_PERIKSA), ''),
            'demamSebelumTransfusi' => '',
            'tandaVital' => array_fill_keys(array_keys(ReaksiTransfusiOptions::WAKTU_TANDA_VITAL), $tandaVitalKosong),
            'gejala' => array_fill_keys(array_keys(ReaksiTransfusiOptions::GEJALA), false),
            'riwayatTransfusi' => [],
            'ttd' => ['petugasName' => '', 'petugasCode' => '', 'petugasDate' => ''],
        ];
    }

    private function bolehDiisi(): bool
    {
        return !$this->isFormLocked && !$this->viewOnly;
    }

    /** Mengisi data kantong dari catatan Obat, Cairan & Darah. Jam selesai tidak tercatat di sana, jadi tetap diisi petugas. */
    public function pakaiKantongTercatat(string $urutan): void
    {
        $kantong = $this->kantongTercatat[$urutan] ?? null;
        if (!$kantong || !$this->bolehDiisi()) {
            return;
        }

        $this->form['nomorKantong'] = $kantong['nomorKantong'];
        $this->form['jenisDarah'] = $kantong['jenisDarah'];
        $this->form['mulaiTransfusi'] = $kantong['mulaiTransfusi'];
        $this->form['volumeDitransfusikan'] = $kantong['volume'];
        $this->resetValidation(['form.nomorKantong', 'form.jenisDarah', 'form.mulaiTransfusi', 'form.volumeDitransfusikan']);
    }

    public function setWaktuTransfusi(string $kolom): void
    {
        if ($this->bolehDiisi() && in_array($kolom, ['mulaiTransfusi', 'selesaiTransfusi'], true)) {
            $this->form[$kolom] = $this->waktuSekarang();
        }
    }

    public function setJamTandaVital(string $waktu): void
    {
        if ($this->bolehDiisi() && isset(ReaksiTransfusiOptions::WAKTU_TANDA_VITAL[$waktu])) {
            $this->form['tandaVital'][$waktu]['jam'] = $this->waktuSekarang('H:i:s');
        }
    }

    /** Suhu biasa diketik "36,7"; disamakan ke titik supaya terbaca sebagai angka. */
    private function samakanDesimalSuhu(): void
    {
        foreach (array_keys(ReaksiTransfusiOptions::WAKTU_TANDA_VITAL) as $waktu) {
            $this->form['tandaVital'][$waktu]['suhu'] = str_replace(',', '.', trim((string) ($this->form['tandaVital'][$waktu]['suhu'] ?? '')));
        }
    }

    /* ===============================
     | PRODUK DARAH 12 JAM SEBELUMNYA
     =============================== */
    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahRiwayat(): bool
    {
        if (!$this->bolehDiisi()) {
            return false;
        }

        $this->validateWithToast(
            [
                'formEntryRiwayat.nomorKantong' => 'required|string|max:50',
                'formEntryRiwayat.jenisDarah' => 'required|string|max:100',
                'formEntryRiwayat.tanggal' => 'required|date_format:d/m/Y',
                'formEntryRiwayat.jamMulai' => 'nullable|date_format:H:i:s',
                'formEntryRiwayat.jamBerhenti' => 'nullable|date_format:H:i:s',
                'formEntryRiwayat.volume' => 'nullable|numeric|min:1',
                'formEntryRiwayat.reaksi' => 'required|in:Ya,Tidak',
            ],
            [
                'formEntryRiwayat.*.required' => ':attribute wajib diisi.',
                'formEntryRiwayat.*.max' => ':attribute maksimal :max karakter.',
                'formEntryRiwayat.tanggal.date_format' => 'Format :attribute harus dd/mm/yyyy.',
                'formEntryRiwayat.*.date_format' => 'Format :attribute harus hh:mm:ss.',
                'formEntryRiwayat.volume.numeric' => ':attribute harus berupa angka.',
                'formEntryRiwayat.volume.min' => ':attribute minimal :min cc.',
                'formEntryRiwayat.reaksi.in' => ':attribute tidak sesuai pilihan.',
            ],
            [
                'formEntryRiwayat.nomorKantong' => 'No. Kantong',
                'formEntryRiwayat.jenisDarah' => 'Jenis Darah',
                'formEntryRiwayat.tanggal' => 'Tanggal',
                'formEntryRiwayat.jamMulai' => 'Jam Mulai',
                'formEntryRiwayat.jamBerhenti' => 'Jam Berhenti',
                'formEntryRiwayat.volume' => 'Volume',
                'formEntryRiwayat.reaksi' => 'Reaksi Transfusi',
            ],
        );

        $riwayatBaru = [
            ...array_replace(ReaksiTransfusiOptions::barisRiwayatKosong(), $this->formEntryRiwayat),
            'nomorKantong' => trim((string) $this->formEntryRiwayat['nomorKantong']),
            'petugas' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            function (array $rows) use ($riwayatBaru) {
                if (collect($rows)->contains(fn($row) => strcasecmp($row['nomorKantong'] ?? '', $riwayatBaru['nomorKantong']) === 0)) {
                    throw new \RuntimeException('No. kantong ' . $riwayatBaru['nomorKantong'] . ' sudah ada dalam daftar.');
                }
                return [...$rows, $riwayatBaru];
            },
            'Tambah produk darah kantong ' . $riwayatBaru['nomorKantong'],
            'Produk darah tersimpan.',
        );
        if ($tersimpan) {
            $this->formEntryRiwayat = ReaksiTransfusiOptions::barisRiwayatKosong();
        }

        return $tersimpan;
    }

    /** Tombol × di kotak isian. */
    public function batalRiwayat(): void
    {
        $this->formEntryRiwayat = ReaksiTransfusiOptions::barisRiwayatKosong();
        $this->resetValidation();
    }

    public function hapusRiwayat(int $index): void
    {
        $riwayatDihapus = array_values($this->form['riwayatTransfusi'] ?? [])[$index] ?? null;
        if (!$riwayatDihapus || !$this->bolehDiisi()) {
            return;
        }

        // Dicocokkan lewat ISI baris, bukan nomor urut: petugas lain bisa baru saja mengubah daftarnya.
        $this->simpanPerubahanBaris(
            function (array $rows) use ($riwayatDihapus) {
                $posisi = array_search($riwayatDihapus, $rows);
                if ($posisi !== false) {
                    unset($rows[$posisi]);
                }
                return array_values($rows);
            },
            'Hapus produk darah kantong ' . (($riwayatDihapus['nomorKantong'] ?? '') ?: '-'),
            'Produk darah dihapus.',
        );
    }

    /** Tambah/hapus baris langsung tersimpan sebagai draft; isian lain di formulir ikut tersimpan. */
    private function simpanPerubahanBaris(callable $ubahRows, string $logVerb, string $pesan): bool
    {
        $key = $this->editingKey ?: (string) Str::uuid();

        try {
            $this->persistEntry($key, false, $logVerb, $ubahRows);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan produk darah: ' . $e->getMessage());
            return false;
        }

        $this->editingKey = $key;
        $this->dispatch('reaksi-transfusi-ri-bersih');
        $this->dispatch('toast', type: 'success', message: $pesan);

        return true;
    }

    /** Baris yang diketik tapi belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        $adaIsi = collect($this->formEntryRiwayat)->except('reaksi')->contains(fn($nilai) => filled($nilai));
        if ($adaIsi) {
            $this->dispatch('toast', type: 'error', message: 'Masih ada baris yang diketik tapi belum tersimpan. Tekan Enter di kolom terakhir, atau kosongkan dengan tombol ×.');
        }

        return $adaIsi;
    }

    /* ===============================
     | VALIDASI (saat TTD & kunci)
     =============================== */
    protected function rules(): array
    {
        $rules = [
            'form.bangsalUnit' => 'required|string|max:200',
            'form.diagnosaKlinis' => 'required|string|max:500',
            'form.jenisDarah' => 'required|string|max:100',
            'form.mulaiTransfusi' => 'required|date_format:d/m/Y H:i:s',
            'form.selesaiTransfusi' => 'required|date_format:d/m/Y H:i:s|after_or_equal:form.mulaiTransfusi',
            'form.nomorKantong' => 'required|string|max:50',
            'form.volumeDitransfusikan' => 'required|numeric|min:1',
            'form.demamSebelumTransfusi' => 'required|in:Ya,Tidak',
        ];
        foreach (array_keys(ReaksiTransfusiOptions::DAFTAR_PERIKSA) as $kunci) {
            $rules["form.daftarPeriksa.{$kunci}"] = 'required|in:Ya,Tidak';
        }
        foreach (array_keys(ReaksiTransfusiOptions::WAKTU_TANDA_VITAL) as $waktu) {
            $rules["form.tandaVital.{$waktu}.jam"] = 'nullable|date_format:H:i:s';
            $rules["form.tandaVital.{$waktu}.suhu"] = 'nullable|numeric|min:0';
            $rules["form.tandaVital.{$waktu}.frekuensiNafas"] = 'nullable|numeric|min:0';
            $rules["form.tandaVital.{$waktu}.nadi"] = 'nullable|numeric|min:0';
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            // Pesan khusus harus di atas form.*: Laravel memakai kunci pertama yang cocok.
            'form.demamSebelumTransfusi.required' => 'Wajib dijawab Demam atau Tidak Demam.',
            'form.*.required' => ':attribute wajib diisi.',
            'form.daftarPeriksa.*.required' => 'Wajib dijawab Ya atau Tidak.',
            'form.*.max' => ':attribute maksimal :max karakter.',
            'form.*.date_format' => 'Format :attribute harus dd/mm/yyyy hh:mm:ss.',
            'form.selesaiTransfusi.after_or_equal' => ':attribute tidak boleh sebelum Mulai Transfusi.',
            'form.volumeDitransfusikan.numeric' => ':attribute harus berupa angka.',
            'form.volumeDitransfusikan.min' => ':attribute minimal :min cc.',
            'form.tandaVital.*.jam.date_format' => 'Format jam harus hh:mm:ss.',
            'form.tandaVital.*.*.numeric' => ':attribute harus berupa angka.',
            'form.tandaVital.*.*.min' => ':attribute tidak boleh kurang dari :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.bangsalUnit' => 'Bangsal / Unit',
            'form.diagnosaKlinis' => 'Diagnosa Klinis',
            'form.jenisDarah' => 'Jenis Darah',
            'form.mulaiTransfusi' => 'Mulai Transfusi',
            'form.selesaiTransfusi' => 'Selesai Transfusi',
            'form.nomorKantong' => 'No. Kantong Darah',
            'form.volumeDitransfusikan' => 'Volume',
            ...collect(array_keys(ReaksiTransfusiOptions::WAKTU_TANDA_VITAL))->flatMap(fn($waktu) => [
                "form.tandaVital.{$waktu}.suhu" => 'Suhu',
                "form.tandaVital.{$waktu}.frekuensiNafas" => 'Frekuensi nafas',
                "form.tandaVital.{$waktu}.nadi" => 'Nadi',
            ])->all(),
        ];
    }

    /* ===============================
     | SIKLUS ENTRI
     =============================== */
    public function entryIsFinal(array $entri): bool
    {
        return (bool) ($entri['finalized'] ?? false);
    }

    // Daftar produk darah SELALU diambil dari DB (bukan dari layar) lalu diubah lewat $ubahRows, supaya
    // baris yang baru ditambahkan petugas lain di laporan yang sama tidak tertimpa.
    private function persistEntry(string $id, bool $finalized, string $logVerb, ?callable $ubahRows = null): void
    {
        $this->samakanDesimalSuhu();
        $this->form['tglLaporan'] = ($this->form['tglLaporan'] ?? '') ?: $this->waktuSekarang();

        $form = $this->form;
        if (!$finalized) {
            // Draft tidak boleh membawa stempel TTD.
            $form['ttd'] = ['petugasName' => '', 'petugasCode' => '', 'petugasDate' => ''];
        }

        DB::transaction(function () use ($id, $finalized, $logVerb, $ubahRows, $form) {
            $this->lockRIRow($this->riHdrNo);

            $fresh = $this->findDataRI($this->riHdrNo) ?: [];
            $daftarEntri = array_values((array) ($fresh['reaksiTransfusiRI'] ?? []));
            $index = collect($daftarEntri)->search(fn($entri) => ($entri['id'] ?? null) === $id);
            if ($index === false && $this->editingKey) {
                throw new \RuntimeException('Laporan ini sudah dihapus petugas lain, simpan dibatalkan.');
            }
            $entriLama = $index === false ? [] : $daftarEntri[$index];
            if ($entriLama && $this->entryIsFinal($entriLama)) {
                throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
            }

            $rowsTersimpan = array_values((array) data_get($entriLama, 'form.riwayatTransfusi', []));
            $form['riwayatTransfusi'] = $ubahRows ? $ubahRows($rowsTersimpan) : $rowsTersimpan;

            $entri = [
                'id' => $id,
                'createdAt' => $entriLama['createdAt'] ?? $this->waktuSekarang(),
                'createdBy' => $entriLama['createdBy'] ?? [
                    'code' => auth()->user()->myuser_code ?? '',
                    'name' => auth()->user()->myuser_name ?? '',
                ],
                'form' => $form,
                'finalized' => $finalized,
            ];
            if ($index === false) {
                $daftarEntri[] = $entri;
            } else {
                $daftarEntri[$index] = $entri;
            }

            $fresh['reaksiTransfusiRI'] = $daftarEntri;
            $this->updateJsonRI((int) $this->riHdrNo, $fresh);
            $this->daftarReaksiTransfusi = $daftarEntri;
            $this->form = $form;

            $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb . ' Laporan Reaksi Transfusi — kantong ' . ($form['nomorKantong'] ?: '-') . ' (' . $form['tglLaporan'] . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
    }

    #[On('simpan-reaksi-transfusi-ri')]
    public function saveDraft(): void
    {
        if (!$this->bolehDiisi()) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            return;
        }

        try {
            $this->persistEntry($this->editingKey ?: (string) Str::uuid(), false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft laporan reaksi transfusi tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /** TTD petugas = aksi terakhir; sekaligus mengunci entri. Stempel baru ditulis SESUDAH validasi lolos. */
    public function ttdPetugas(): void
    {
        if (!$this->bolehDiisi()) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menandatangani.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            return;
        }

        $this->samakanDesimalSuhu();
        $this->validateWithToast();

        $stempelSebelumnya = $this->form['ttd'];
        $this->form['ttd'] = [
            'petugasName' => auth()->user()->myuser_name ?? '',
            'petugasCode' => auth()->user()->myuser_code ?? '',
            'petugasDate' => $this->waktuSekarang(),
        ];

        try {
            $this->persistEntry($this->editingKey ?: (string) Str::uuid(), true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Laporan reaksi transfusi ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->form['ttd'] = $stempelSebelumnya;
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->form['ttd'] = $stempelSebelumnya;
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    private function muatEntri(string $id, bool $hanyaLihat): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entri = collect($this->daftarReaksiTransfusi)->firstWhere('id', $id);
        if (!$entri) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }
        if (!$hanyaLihat && $this->entryIsFinal($entri)) {
            $this->dispatch('toast', type: 'error', message: 'Entri sudah terkunci — gunakan Lihat, atau minta Buka Kunci.');
            return;
        }

        $this->cancelEdit();
        $this->form = array_replace_recursive($this->defaultForm(), (array) ($entri['form'] ?? []));
        $this->form['riwayatTransfusi'] = array_values((array) data_get($entri, 'form.riwayatTransfusi', []));
        $this->editingKey = $id;
        $this->viewOnly = $hanyaLihat;
        $this->bukaFormulir();
    }

    public function editEntry(string $id): void
    {
        $this->muatEntri($id, false);
    }

    public function viewEntry(string $id): void
    {
        $this->muatEntri($id, true);
    }

    public function cancelEdit(): void
    {
        $this->form = $this->defaultForm();
        $this->formEntryRiwayat = ReaksiTransfusiOptions::barisRiwayatKosong();
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-reaksi-transfusi-ri');
    }

    public function hapus(string $id): void
    {
        // Guard SERVER — guard blade saja bisa ditembus lewat wire:click.
        if (!auth()->user()?->can('ri.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }

        $this->ubahEntriTersimpan(
            $id,
            function (array $daftarEntri, int $index) {
                unset($daftarEntri[$index]);
                return array_values($daftarEntri);
            },
            'Hapus Laporan Reaksi Transfusi',
            'Laporan reaksi transfusi dihapus.',
        );
    }

    /** Buka kunci — mencabut kunci + TTD petugas; entri kembali draft untuk dikoreksi. */
    public function bukaKunci(string $id): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }

        $this->ubahEntriTersimpan(
            $id,
            function (array $daftarEntri, int $index) {
                $daftarEntri[$index]['finalized'] = false;
                $daftarEntri[$index]['form']['ttd'] = ['petugasName' => '', 'petugasCode' => '', 'petugasDate' => ''];
                return $daftarEntri;
            },
            'Buka kunci Laporan Reaksi Transfusi',
            'Kunci dibuka — entri kembali draft & TTD petugas dicabut.',
        );
    }

    /** Mengubah satu entri langsung di DB (hapus / buka kunci) beserta catatan log-nya. */
    private function ubahEntriTersimpan(string $id, callable $ubah, string $logVerb, string $pesan): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang — form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($id, $ubah, $logVerb) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $daftarEntri = array_values((array) ($fresh['reaksiTransfusiRI'] ?? []));
                $index = collect($daftarEntri)->search(fn($entri) => ($entri['id'] ?? null) === $id);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan atau sudah dihapus.');
                }
                $nomorKantong = data_get($daftarEntri[$index], 'form.nomorKantong') ?: '-';
                $tglLaporan = data_get($daftarEntri[$index], 'form.tglLaporan') ?: '-';

                $fresh['reaksiTransfusiRI'] = $ubah($daftarEntri, $index);
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->daftarReaksiTransfusi = $fresh['reaksiTransfusiRI'];

                $this->appendAdminLogRI((int) $this->riHdrNo, "{$logVerb} — kantong {$nomorKantong} ({$tglLaporan}) oleh " . (auth()->user()->myuser_name ?? '-'), 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            $this->dispatch('toast', type: 'success', message: $pesan);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function cetak(string $id)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entri = collect($this->daftarReaksiTransfusi)->firstWhere('id', $id);
        if (!$entri) {
            $this->dispatch('toast', type: 'error', message: 'Data laporan tidak ditemukan.');
            return;
        }

        try {
            $dokumen = $this->findDataRI($this->riHdrNo) ?: [];
            $pasien = $this->findDataMasterPasien($this->regNo ?? '')['pasien'] ?? [];

            $data = array_merge($pasien, [
                'entry' => $entri,
                'noPelayanan' => $dokumen['noBooking'] ?? '',
                'tglPelayanan' => $dokumen['entryDate'] ?? '',
                'identitasRs' => DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first(),
                'ttdPetugasPath' => TtdUser::pathBerkasDariKode(data_get($entri, 'form.ttd.petugasCode')),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.reaksi-transfusi-ri.cetak-reaksi-transfusi-ri-print', ['data' => $data])->setPaper('A4');

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak Laporan Reaksi Transfusi.');
            return response()->streamDownload(fn() => print $pdf->output(), 'reaksi-transfusi-ri-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

<div>
    {{-- ══ KARTU DAFTAR ══ --}}
    <x-modul-dokumen.kartu judul="Laporan Reaksi Transfusi Darah" :jumlah="count($daftarReaksiTransfusi)" satuan="laporan"
        tombol="Isi Formulir Baru" :nonaktif="!$riHdrNo || $isFormLocked">
        <x-slot:deskripsi>Diisi setiap pemberian transfusi selesai (WB, PRC, TC), lalu dicetak dan dikembalikan ke Bank Darah. Bila terjadi reaksi, sertakan kantong darah yang sudah diberikan.</x-slot:deskripsi>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Tanggal Laporan', 'Kantong Darah', 'Gejala / Tanda Klinis', 'Petugas (TTD)', 'Status' => 'w-24', 'Aksi' => 'w-56']">
            @forelse (collect($daftarReaksiTransfusi)->sortByDesc(fn($entri) => strtotime(strtr(data_get($entri, 'form.tglLaporan') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entri)
                @php
                    $idEntri = $entri['id'] ?? '';
                    $isFinal = $this->entryIsFinal($entri);
                    $isiForm = $entri['form'] ?? [];
                    $gejalaAda = array_filter($gejalaOptions, fn($kunci) => !empty($isiForm['gejala'][$kunci]), ARRAY_FILTER_USE_KEY);
                @endphp
                <tbody wire:key="reaksi-transfusi-ri-entri-{{ $idEntri ?: $loop->index }}" x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                    <tr @click="open = !open" class="align-top cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800/60">
                        <td class="px-2 py-3 text-center align-middle">
                            <svg class="w-4 h-4 mx-auto transition-transform text-muted" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                            </svg>
                        </td>
                        <td class="ds-td-strong whitespace-nowrap">{{ ($isiForm['tglLaporan'] ?? '') ?: '-' }}</td>
                        <td>
                            <div class="font-medium">{{ ($isiForm['nomorKantong'] ?? '') ?: '-' }}</div>
                            <div class="text-muted dark:text-gray-400">{{ ($isiForm['jenisDarah'] ?? '') ?: '-' }}</div>
                        </td>
                        <td>
                            @if ($gejalaAda)
                                <span class="text-error dark:text-rose-400">{{ implode(', ', $gejalaAda) }}</span>
                            @else
                                Tidak ada
                            @endif
                        </td>
                        <td>
                            <x-modul-dokumen.status-ttd :nama="$isFinal ? ($isiForm['ttd']['petugasName'] ?? '') : ''" :waktu="$isFinal ? ($isiForm['ttd']['petugasDate'] ?? '') : ''" />
                        </td>
                        <td class="ds-c"><x-modul-dokumen.status-entri :final="$isFinal" /></td>
                        <td class="ds-c whitespace-nowrap" @click.stop>
                            <x-modul-dokumen.aksi-entri jalur="ri" kunci="{{ $idEntri }}" :final="$isFinal" :terkunci="$isFormLocked"
                                :bisaDiubah="filled($idEntri)" judulBukaKunci="Buka Kunci Laporan Reaksi Transfusi"
                                konfirmasiHapus="Yakin hapus laporan reaksi transfusi ini?" />
                        </td>
                    </tr>

                    {{-- RINCIAN --}}
                    <tr x-show="open" x-cloak>
                        <td colspan="7" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                            <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-3">
                                @foreach ([
                                    'Bangsal / Unit' => $isiForm['bangsalUnit'] ?? '',
                                    'Diagnosa Klinis' => $isiForm['diagnosaKlinis'] ?? '',
                                    'Volume Ditransfusikan' => filled($isiForm['volumeDitransfusikan'] ?? '') ? $isiForm['volumeDitransfusikan'] . ' cc' : '',
                                    'Mulai Transfusi' => $isiForm['mulaiTransfusi'] ?? '',
                                    'Selesai Transfusi' => $isiForm['selesaiTransfusi'] ?? '',
                                    'Sebelum Transfusi' => ['Ya' => 'Demam', 'Tidak' => 'Tidak Demam'][$isiForm['demamSebelumTransfusi'] ?? ''] ?? '',
                                ] as $label => $nilai)
                                    <div>
                                        <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">{{ $label }}</dt>
                                        <dd class="mt-0.5 text-ink dark:text-gray-200">{{ filled($nilai) ? $nilai : '-' }}</dd>
                                    </div>
                                @endforeach
                                @foreach ($daftarPeriksaOptions as $kunci => $label)
                                    <div>
                                        <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">{{ $label }}</dt>
                                        <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($isiForm['daftarPeriksa'][$kunci] ?? '') ?: 'Belum diisi' }}</dd>
                                    </div>
                                @endforeach
                                @foreach ($waktuTandaVitalOptions as $waktu => $label)
                                    <div class="md:col-span-3">
                                        <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">{{ $label }}</dt>
                                        <dd class="mt-0.5">
                                            <x-modul-dokumen.nilai-berlabel :isi="[
                                                'Jam' => $isiForm['tandaVital'][$waktu]['jam'] ?? '',
                                                'Suhu' => [$isiForm['tandaVital'][$waktu]['suhu'] ?? '', '°C'],
                                                'Nafas' => [$isiForm['tandaVital'][$waktu]['frekuensiNafas'] ?? '', 'x/mnt'],
                                                'Nadi' => [$isiForm['tandaVital'][$waktu]['nadi'] ?? '', 'x/mnt'],
                                            ]" />
                                        </dd>
                                    </div>
                                @endforeach
                                <div class="md:col-span-3">
                                    <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Produk Darah 12 Jam Sebelumnya</dt>
                                    <dd class="mt-0.5 text-ink dark:text-gray-200">
                                        @forelse ($isiForm['riwayatTransfusi'] ?? [] as $row)
                                            <div>{{ ($row['nomorKantong'] ?? '') ?: '-' }} &middot; {{ ($row['jenisDarah'] ?? '') ?: '-' }} &middot; {{ ($row['tanggal'] ?? '') ?: '-' }} &middot; Reaksi: {{ ($row['reaksi'] ?? '') ?: '-' }}</div>
                                        @empty
                                            Tidak ada
                                        @endforelse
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
    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORMULIR ══ --}}
    <x-modal name="rm-reaksi-transfusi-ri-{{ $riHdrNo ?? 'init' }}" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="rm-reaksi-transfusi-ri-{{ $riHdrNo ?? 'init' }}" wireKey="rm-reaksi-transfusi-ri-{{ $riHdrNo ?? 'init' }}-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Laporan Reaksi Transfusi Darah', 'saveEvent' => 'simpan-reaksi-transfusi-ri']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:reaksi-transfusi-ri-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Laporan Reaksi Transfusi Darah"
                ikon="M12 3l5.5 6.5a5.5 5.5 0 11-11 0L12 3z"
                jalur="RI" :jumlah="count($daftarReaksiTransfusi)" :readOnly="$isFormLocked">
                Untuk data dan investigasi reaksi transfusi produk darah WB, PRC, TC.
            </x-modul-dokumen.header>

            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="reaksi-transfusi-ri-display-pasien-{{ $riHdrNo ?? 'init' }}" />
            </div>

            <div class="flex-1 px-4 py-4 space-y-4"
                wire:key="{{ $this->renderKey('modal-reaksi-transfusi-ri', [$riHdrNo ?? 'new']) }}">
                @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                @if ($isFormLocked)
                    <x-modul-dokumen.banner jenis="terkunci" />
                @endif
                @if ($viewOnly)
                    <x-modul-dokumen.banner jenis="lihat" />
                @elseif ($editingKey && !$isFormLocked)
                    <x-modul-dokumen.banner jenis="lanjut" />
                @endif

                <fieldset @disabled($formReadOnly) class="min-w-0 space-y-4">
                    {{-- 1. DATA TRANSFUSI --}}
                    <x-border-form title="1. Data Transfusi">
                        @if ($kantongTercatat && !$formReadOnly)
                            <div class="max-w-xl mb-4">
                                <x-input-label value="Ambil dari kantong yang sudah dicatat di Obat, Cairan & Darah" />
                                <x-select-input wire:change="pakaiKantongTercatat($event.target.value)" class="mt-1">
                                    <option value="">— pilih kantong, atau ketik sendiri di bawah —</option>
                                    @foreach ($kantongTercatat as $urutan => $kantong)
                                        <option value="{{ $urutan }}">{{ $kantong['nomorKantong'] ?: '-' }} · {{ $kantong['jenisDarah'] }} · {{ $kantong['mulaiTransfusi'] }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                        @endif

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
                            <div>
                                <x-input-label value="Bangsal / Unit" required class="mb-1" />
                                <x-ruangan-combobox wireModelNama="form.bangsalUnit" sumber="semua" :disabled="$formReadOnly"
                                    placeholder="Ketik nama ruangan / unit…" :error="$errors->has('form.bangsalUnit')" />
                                <x-input-error :messages="$errors->get('form.bangsalUnit')" class="mt-1" />
                            </div>
                            <div class="xl:col-span-4">
                                <x-input-label value="Diagnosa Klinis" required />
                                <x-text-input wire:model="form.diagnosaKlinis" :disabled="$formReadOnly" :error="$errors->has('form.diagnosaKlinis')" maxlength="500" class="w-full mt-1" />
                                <x-input-error :messages="$errors->get('form.diagnosaKlinis')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="No. Kantong Darah" required />
                                <x-text-input wire:model="form.nomorKantong" :disabled="$formReadOnly" :error="$errors->has('form.nomorKantong')" maxlength="50" class="w-full mt-1" />
                                <x-input-error :messages="$errors->get('form.nomorKantong')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Jenis Darah" required class="mb-1" />
                                <x-combobox wireModel="form.jenisDarah" :options="$jenisDarahOptions" :disabled="$formReadOnly" placeholder="Pilih / ketik jenis darah"
                                    maxlength="100" judulDaftar="jenis darah" :error="$errors->has('form.jenisDarah')" />
                                <x-input-error :messages="$errors->get('form.jenisDarah')" class="mt-1" />
                            </div>
                            @foreach (['mulaiTransfusi' => 'Mulai Transfusi', 'selesaiTransfusi' => 'Selesai Transfusi'] as $kolom => $label)
                                <div>
                                    <x-input-label :value="$label" required />
                                    <div class="flex items-center gap-1 mt-1">
                                        <x-text-input wire:model="form.{{ $kolom }}" :disabled="$formReadOnly" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('form.' . $kolom)" class="w-full" />
                                        @unless ($formReadOnly)
                                            <x-now-button wire:click="setWaktuTransfusi('{{ $kolom }}')" />
                                        @endunless
                                    </div>
                                    <x-input-error :messages="$errors->get('form.' . $kolom)" class="mt-1" />
                                </div>
                            @endforeach
                            <div>
                                <x-input-label value="Volume Ditransfusikan (cc)" required />
                                <x-text-input wire:model="form.volumeDitransfusikan" inputmode="numeric" :disabled="$formReadOnly" :error="$errors->has('form.volumeDitransfusikan')" class="w-full mt-1" />
                                <x-input-error :messages="$errors->get('form.volumeDitransfusikan')" class="mt-1" />
                            </div>
                        </div>
                    </x-border-form>

                    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
                        {{-- 2. DAFTAR PERIKSA: nyala = Ya, mati = Tidak. Yang belum disentuh tetap kosong, tidak dianggap Tidak. --}}
                        <x-border-form title="2. Daftar Periksa">
                            <div class="divide-y divide-hairline dark:divide-gray-700">
                                @foreach ([...collect($daftarPeriksaOptions)->mapWithKeys(fn($label, $kunci) => ['daftarPeriksa.' . $kunci => [$label, 'Ya', 'Tidak']])->all(), 'demamSebelumTransfusi' => ['Sebelum transfusi demam?', 'Demam', 'Tidak Demam']] as $jalurIsian => [$label, $teksYa, $teksTidak])
                                    <div wire:key="periksa-{{ $jalurIsian }}" class="py-2">
                                        <div class="flex items-center justify-between gap-4">
                                            <span class="text-sm text-ink dark:text-gray-200">{{ $label }} <span class="text-red-500">*</span></span>
                                            <x-toggle-alpine class="w-40 shrink-0" :disabled="$formReadOnly" :aria-label="$label"
                                                x-bind:checked="$wire.form.{{ $jalurIsian }} === 'Ya'"
                                                x-on:change="$wire.form.{{ $jalurIsian }} = $el.checked ? 'Ya' : 'Tidak'">
                                                <span x-text="{ Ya: '{{ $teksYa }}', Tidak: '{{ $teksTidak }}' }[$wire.form.{{ $jalurIsian }}] ?? 'Belum diisi'"></span>
                                            </x-toggle-alpine>
                                        </div>
                                        <x-input-error :messages="$errors->get('form.' . $jalurIsian)" class="mt-1 text-right" />
                                    </div>
                                @endforeach
                            </div>
                        </x-border-form>

                        {{-- 3. TANDA VITAL --}}
                        <x-border-form title="3. Tanda Vital">
                            <div class="space-y-4">
                                @foreach ($waktuTandaVitalOptions as $waktu => $judulWaktu)
                                    <div wire:key="tanda-vital-{{ $waktu }}">
                                        <div class="mb-2 text-sm font-semibold text-ink dark:text-gray-200">{{ $judulWaktu }}</div>
                                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-[minmax(0,1.6fr)_repeat(3,minmax(0,1fr))]">
                                            <div>
                                                <x-input-label value="Jam" />
                                                <div class="flex items-center gap-1 mt-1">
                                                    <x-text-input wire:model="form.tandaVital.{{ $waktu }}.jam" :disabled="$formReadOnly" placeholder="HH:mm:ss" :error="$errors->has('form.tandaVital.' . $waktu . '.jam')" class="w-full !px-2" />
                                                    @unless ($formReadOnly)
                                                        <x-now-button wire:click="setJamTandaVital('{{ $waktu }}')" />
                                                    @endunless
                                                </div>
                                                <x-input-error :messages="$errors->get('form.tandaVital.' . $waktu . '.jam')" class="mt-1" />
                                            </div>
                                            @foreach (['suhu' => 'Suhu (°C)', 'frekuensiNafas' => 'Nafas (x/mnt)', 'nadi' => 'Nadi (x/mnt)'] as $kolom => $label)
                                                <div>
                                                    <x-input-label :value="$label" class="whitespace-nowrap" />
                                                    <x-text-input wire:model="form.tandaVital.{{ $waktu }}.{{ $kolom }}" inputmode="decimal" :disabled="$formReadOnly" :error="$errors->has('form.tandaVital.' . $waktu . '.' . $kolom)" class="w-full mt-1 !px-2" />
                                                    <x-input-error :messages="$errors->get('form.tandaVital.' . $waktu . '.' . $kolom)" class="mt-1" />
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </x-border-form>
                    </div>

                    {{-- 4. GEJALA --}}
                    <x-border-form title="4. Gejala dan Tanda Klinis">
                        <p class="mb-3 text-sm text-muted dark:text-gray-400">Nyalakan gejala yang terjadi. Bila tidak ada reaksi, biarkan semuanya mati.</p>
                        <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4">
                            @foreach ($gejalaOptions as $kunci => $label)
                                <x-toggle-alpine wire:key="gejala-{{ $kunci }}" wire:model="form.gejala.{{ $kunci }}" :disabled="$formReadOnly" :label="$label" />
                            @endforeach
                        </div>
                    </x-border-form>

                    {{-- 5. PRODUK DARAH 12 JAM SEBELUMNYA --}}
                    <x-border-form title="5. Produk Darah yang Diberikan 12 Jam Sebelumnya">
                        <div class="space-y-3">
                            @unless ($formReadOnly)
                                <x-modul-dokumen.kotak-entri simpan="tambahRiwayat" batal="batalRiwayat" wire:key="reaksi-transfusi-riwayat-entri"
                                    class="grid-cols-2 sm:grid-cols-3 min-[1360px]:grid-cols-[repeat(24,minmax(0,1fr))]">
                                    <div class="min-[1360px]:col-span-4">
                                        <x-input-label value="No. Kantong" required class="whitespace-nowrap" />
                                        <x-text-input wire:model="formEntryRiwayat.nomorKantong" maxlength="50" :error="$errors->has('formEntryRiwayat.nomorKantong')" class="w-full mt-1 !px-2" />
                                        <x-input-error :messages="$errors->get('formEntryRiwayat.nomorKantong')" class="mt-1" />
                                    </div>
                                    <div class="min-[1360px]:col-span-5">
                                        <x-input-label value="Jenis Darah" required class="mb-1 whitespace-nowrap" />
                                        <x-combobox wireModel="formEntryRiwayat.jenisDarah" :options="$jenisDarahOptions" placeholder="Pilih / ketik"
                                            maxlength="100" judulDaftar="jenis darah" :error="$errors->has('formEntryRiwayat.jenisDarah')" />
                                        <x-input-error :messages="$errors->get('formEntryRiwayat.jenisDarah')" class="mt-1" />
                                    </div>
                                    @foreach (['tanggal' => ['Tanggal', 'dd/mm/yyyy', true], 'jamMulai' => ['Mulai', 'HH:mm:ss', false], 'jamBerhenti' => ['Berhenti', 'HH:mm:ss', false]] as $kolom => [$label, $contoh, $wajib])
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label :value="$label" :required="$wajib" class="whitespace-nowrap" />
                                            <x-text-input wire:model="formEntryRiwayat.{{ $kolom }}" placeholder="{{ $contoh }}" :error="$errors->has('formEntryRiwayat.' . $kolom)" class="w-full mt-1 !px-2" />
                                            <x-input-error :messages="$errors->get('formEntryRiwayat.' . $kolom)" class="mt-1" />
                                        </div>
                                    @endforeach
                                    <div class="min-[1360px]:col-span-2">
                                        <x-input-label value="Volume (cc)" class="whitespace-nowrap" />
                                        <x-text-input wire:model="formEntryRiwayat.volume" inputmode="numeric" :error="$errors->has('formEntryRiwayat.volume')" class="w-full mt-1 !px-2" />
                                        <x-input-error :messages="$errors->get('formEntryRiwayat.volume')" class="mt-1" />
                                    </div>
                                    <div class="min-[1360px]:col-span-3">
                                        <x-input-label value="Reaksi" class="whitespace-nowrap" />
                                        <x-select-input wire:model="formEntryRiwayat.reaksi" :error="$errors->has('formEntryRiwayat.reaksi')" class="mt-1 !pl-2 !pr-8">
                                            <option value="Tidak">Tidak</option>
                                            <option value="Ya">Ya</option>
                                        </x-select-input>
                                    </div>
                                    <x-slot:petunjuk>
                                        <strong>Enter</strong> = pindah kolom. Panah atas / bawah = ganti pilihan. <strong>Enter</strong> di kolom Reaksi = langsung tersimpan beserta nama petugasnya.
                                    </x-slot:petunjuk>
                                </x-modul-dokumen.kotak-entri>
                            @endunless

                            <div class="overflow-x-auto border bg-canvas rounded-2xl border-hairline dark:border-gray-700">
                                <table class="ds-table ds-table-entri">
                                    <thead>
                                        <tr>
                                            <th class="w-10 ds-c">No</th>
                                            <th>Kantong &amp; Petugas</th>
                                            <th>Jenis Darah</th>
                                            <th>Pemberian</th>
                                            <th class="w-24">Reaksi</th>
                                            <th class="ds-c w-14">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($form['riwayatTransfusi'] ?? [] as $indexRiwayat => $row)
                                            <tr wire:key="riwayat-transfusi-{{ $indexRiwayat }}">
                                                <td class="ds-c ds-td-meta">{{ $indexRiwayat + 1 }}</td>
                                                <td>
                                                    <div class="ds-td-strong !text-base">{{ ($row['nomorKantong'] ?? '') ?: '-' }}</div>
                                                    <div class="ds-td-meta !text-sm">{{ ($row['petugas'] ?? '') ?: '-' }}</div>
                                                </td>
                                                <td class="!text-base">{{ ($row['jenisDarah'] ?? '') ?: '-' }}</td>
                                                <td>
                                                    <x-modul-dokumen.nilai-berlabel :isi="[
                                                        'Tanggal' => $row['tanggal'] ?? '',
                                                        'Mulai' => $row['jamMulai'] ?? '',
                                                        'Berhenti' => $row['jamBerhenti'] ?? '',
                                                        'Volume' => [$row['volume'] ?? '', 'cc'],
                                                    ]" />
                                                </td>
                                                <td class="!text-base"><span @class(['font-semibold text-error dark:text-rose-400' => ($row['reaksi'] ?? '') === 'Ya'])>{{ ($row['reaksi'] ?? '') ?: '-' }}</span></td>
                                                <td class="ds-c">
                                                    @unless ($formReadOnly)
                                                        <x-hapus-button :action="'hapusRiwayat(' . $indexRiwayat . ')'" title="Hapus Produk Darah" :message="'Yakin hapus kantong ' . ($row['nomorKantong'] ?? '') . '? Baris langsung terhapus dari laporan tersimpan.'" />
                                                    @else
                                                        <span class="text-muted-soft">&mdash;</span>
                                                    @endunless
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="6" class="italic ds-c text-muted-soft">Belum ada produk darah lain dalam 12 jam sebelumnya.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </x-border-form>

                    {{-- 6. TANDA TANGAN --}}
                    <x-border-form title="6. Mengetahui">
                        <div class="max-w-md mx-auto">
                            <x-signature.ttd-petugas :framed="false" :allowClear="false" :ttd="$form['ttd']['petugasName'] ?? ''"
                                :date="$form['ttd']['petugasDate'] ?? ''" :code="$form['ttd']['petugasCode'] ?? ''" :locked="$formReadOnly"
                                sign="ttdPetugas" nameLabel="Petugas" dateLabel="Waktu TTD" signLabel="TTD Petugas & Kunci" />
                            <p class="mt-2 text-xs text-center text-muted dark:text-gray-400">Menandatangani = mengunci laporan ini.</p>
                        </div>
                    </x-border-form>
                </fieldset>
            </div>

            <x-modul-dokumen.footer :lihat="$viewOnly || $isFormLocked" :mengedit="$editingKey">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong>.
            </x-modul-dokumen.footer>
        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

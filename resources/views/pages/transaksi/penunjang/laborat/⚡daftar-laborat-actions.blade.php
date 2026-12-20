<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Services\SatuSehat\Kirim\Rj\LabRj;
use App\Services\SatuSehat\Kirim\Ugd\LabUgd;
use App\Support\PenanggungJawabPenunjang;

new class extends Component {
    use WithRenderVersioningTrait;
    // EMR traits dipakai untuk appendAdminLog{RJ,UGD,RI} + lock{RJ,UGD,RI}Row (audit log ke transaksi induk).
    use EmrRJTrait, EmrUGDTrait, EmrRITrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['lab-actions-modal'];

    /* =======================
     | State
     * ======================= */
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $checkupNo = '';
    public string $activeTab = 'PemeriksaanLab'; // PemeriksaanLab | PemeriksaanLuar | Obat
    public array $headerData = [];

    // Transaksi induk (RJ/UGD/RI) sudah pulang/ditutup/transfer → tombol batal di-disable.
    public bool $indukTerkunci = false;

    // TTD-E dokter penanggung jawab paket (pola perwakilan, seperti radiologi).
    public ?string $kodeDokterPenanggungJawab = null;
    public string $indukTerkunciAlasan = '';

    // -- Tab Badge Counts --
    public int $countDtl = 0;
    public int $countOutDtl = 0;
    public int $countObat = 0;

    // -- Ringkasan Biaya --
    public int $sumPemeriksaan = 0;
    public int $sumPemeriksaanLuar = 0;
    public int $sumObat = 0;
    public int $sumTotal = 0;

    // -- Sub-Tab Menu --
    public array $EmrMenuLab = [['ermMenuId' => 'PemeriksaanLab', 'ermMenuName' => 'Pemeriksaan Laboratorium'], ['ermMenuId' => 'PemeriksaanLuar', 'ermMenuName' => 'Pemeriksaan Luar'], ['ermMenuId' => 'Obat', 'ermMenuName' => 'Obat dan Bahan']];

    /* =======================
     | Mount
     * ======================= */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    /* =======================
     | Open from parent
     * ======================= */
    #[On('lab-actions.open')]
    public function openActions(string $checkupNo): void
    {
        // Role check
        if (!$this->isAllowedRole()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses ke modul Laboratorium.');
            return;
        }

        // Cek emp_id user
        if (empty(auth()->user()->emp_id)) {
            $this->dispatch('toast', type: 'warning', message: 'EMP ID belum diisi di profil user Anda. Data pemeriksa tidak bisa otomatis terisi. Hubungi administrator.');
        }

        $this->checkupNo = $checkupNo;
        $this->activeTab = 'PemeriksaanLab';

        $this->loadHeader();
        $this->loadCounts();
        $this->loadSums();

        $this->incrementVersion('lab-actions-modal');
        $this->dispatch('open-modal', name: 'lab-actions');
    }

    /* =======================
     | Close
     * ======================= */
    public function closeActions(): void
    {
        $this->dispatch('close-modal', name: 'lab-actions');
        $this->reset(['checkupNo', 'headerData', 'countDtl', 'countOutDtl', 'countObat', 'indukTerkunci', 'indukTerkunciAlasan']);
    }

    /* =======================
     | LOAD HEADER
     * ======================= */
    private function loadHeader(): void
    {
        $header = DB::table('lbtxn_checkuphdrs as a')->join('rsmst_pasiens as c', 'a.reg_no', '=', 'c.reg_no')->leftJoin('rsmst_doctors as f', 'a.dr_id', '=', 'f.dr_id')->select('a.checkup_no', DB::raw("to_char(a.checkup_date,'dd/mm/yyyy hh24:mi:ss') as checkup_date"), 'a.reg_no', 'c.reg_name', 'c.sex', DB::raw("to_char(c.birth_date,'dd/mm/yyyy') as birth_date"), 'c.address', 'a.dr_id', 'f.dr_name', 'a.emp_id', 'a.checkup_status', 'a.status_rjri', 'a.ref_no', 'a.checkup_kesimpulan', 'a.ttd_validasi_nama', 'a.ttd_validasi_kode', 'a.dr_penanggung_jawab_id', 'a.dr_penanggung_jawab_nama', DB::raw("to_char(a.ttd_validasi_waktu,'dd/mm/yyyy hh24:mi:ss') as ttd_validasi_waktu"))->where('a.checkup_no', $this->checkupNo)->first();

        $this->headerData = $header ? (array) $header : [];
        $this->evaluasiIndukTerkunci();
    }

    /* =======================
     | STATUS TRANSAKSI INDUK — kunci tombol batal bila induk sudah pulang/
     | ditutup (RJ/UGD: L, RI: P), dibatalkan (F), atau transfer (I: RJ→UGD, UGD→RI).
     | Dipakai untuk men-disable tombol (UX), guard sesungguhnya tetap di method batal.
     * ======================= */
    private function evaluasiIndukTerkunci(): void
    {
        $this->indukTerkunci = false;
        $this->indukTerkunciAlasan = '';

        $statusRjri = strtoupper($this->headerData['status_rjri'] ?? '');
        $refNo = $this->headerData['ref_no'] ?? '';
        if ($refNo === '' || $refNo === null) {
            return;
        }

        if ($statusRjri === 'RJ') {
            $s = DB::table('rstxn_rjhdrs')->where('rj_no', $refNo)->value('rj_status');
            $this->indukTerkunciAlasan = match ($s) {
                'L' => 'Tidak bisa dibatalkan — transaksi RJ sudah ditutup/pulang.',
                'F' => 'Tidak bisa dibatalkan — transaksi RJ sudah dibatalkan.',
                'I' => 'Tidak bisa dibatalkan — transaksi RJ sudah ditransfer ke UGD.',
                default => '',
            };
        } elseif ($statusRjri === 'UGD') {
            $s = DB::table('rstxn_ugdhdrs')->where('rj_no', $refNo)->value('rj_status');
            $this->indukTerkunciAlasan = match ($s) {
                'L' => 'Tidak bisa dibatalkan — transaksi UGD sudah ditutup/pulang.',
                'F' => 'Tidak bisa dibatalkan — transaksi UGD sudah dibatalkan.',
                'I' => 'Tidak bisa dibatalkan — transaksi UGD ditransfer ke rawat inap.',
                default => '',
            };
        } elseif ($statusRjri === 'RI') {
            $s = DB::table('rstxn_rihdrs')->where('rihdr_no', $refNo)->value('ri_status');
            $this->indukTerkunciAlasan = $s === 'P' ? 'Tidak bisa dibatalkan — transaksi RI sudah ditutup.' : '';
        }

        $this->indukTerkunci = $this->indukTerkunciAlasan !== '';
    }

    /* Audit log terpadu — tulis ke userLogs transaksi induk (RJ/UGD/RI) sesuai
       status_rjri. Panggil DI DALAM DB::transaction (lock parent dulu). Kategori MR
       (aksi domain lab/penunjang). Diam bila induk tak diketahui. */
    private function logKeParent(string $statusRjri, $refNo, string $keterangan): void
    {
        if (empty($refNo)) {
            return;
        }
        $ref = (int) $refNo;

        if ($statusRjri === 'RJ') {
            $this->lockRJRow($ref);
            $this->appendAdminLogRJ($ref, $keterangan, 'MR');
        } elseif ($statusRjri === 'UGD') {
            $this->lockUGDRow($ref);
            $this->appendAdminLogUGD($ref, $keterangan, 'MR');
        } elseif ($statusRjri === 'RI') {
            $this->lockRIRow($ref);
            $this->appendAdminLogRI($ref, $keterangan, 'MR');
        }
    }

    /* =======================
     | LOAD COUNTS (tab badges)
     * ======================= */
    private function loadCounts(): void
    {
        if (empty($this->checkupNo)) {
            return;
        }

        $this->countDtl = (int) DB::table('lbtxn_checkupdtls')->where('checkup_no', $this->checkupNo)->count();

        $this->countOutDtl = (int) DB::table('lbtxn_checkupoutdtls')->where('checkup_no', $this->checkupNo)->count();

        $this->countObat = (int) DB::table('lbtxn_checkupobats')->where('checkup_no', $this->checkupNo)->count();
    }

    /* =======================
     | LOAD SUMS (ringkasan biaya)
     * ======================= */
    private function loadSums(): void
    {
        if (empty($this->checkupNo)) {
            return;
        }

        // Total pemeriksaan lab (price dari LBTXN_CHECKUPDTLS)
        $this->sumPemeriksaan = (int) DB::table('lbtxn_checkupdtls')->where('checkup_no', $this->checkupNo)->sum('price');

        // Total pemeriksaan luar (labout_price dari LBTXN_CHECKUPOUTDTLS)
        $this->sumPemeriksaanLuar = (int) DB::table('lbtxn_checkupoutdtls')->where('checkup_no', $this->checkupNo)->sum('labout_price');

        // Total obat/bahan (qty * price dari LBTXN_CHECKUPOBATS)
        $this->sumObat = (int) DB::table('lbtxn_checkupobats')->where('checkup_no', $this->checkupNo)->selectRaw('NVL(SUM(NVL(price, 0) * NVL(qty, 0)), 0) as total')->value('total');

        $this->sumTotal = $this->sumPemeriksaan + $this->sumPemeriksaanLuar + $this->sumObat;
    }

    /* =======================
     | Listener: refresh counts on child tab update
     * ======================= */
    #[On('lab-tab.updated')]
    public function onLabTabUpdated(): void
    {
        $this->loadCounts();
        $this->loadSums();
    }

    /* =======================
     | UPDATE STATUS CHECKUP
     * ======================= */
    /** Nama item yang hasilnya masih kosong — untuk dialog konfirmasi Simpan Hasil Laboratorium. */
    public array $itemHasilKosong = [];

    /**
     * Item hasil yang wajib dicek saat Simpan Hasil: bukan baris judul paket (punya anak), bukan sub-judul
     * berbintang ("*SEDIMEN"), dan tidak disembunyikan dari hasil. Mengembalikan [total, daftar nama yang kosong].
     *
     * @return array{0: int, 1: list<string>}
     */
    private function periksaHasilKosong(): array
    {
        $itemList = DB::table('lbtxn_checkupdtls as d')
            ->join('lbmst_clabitems as b', 'b.clabitem_id', '=', 'd.clabitem_id')
            ->where('d.checkup_no', $this->checkupNo)
            ->whereRaw("NVL(b.hidden_status, 'N') NOT IN ('Y', '1')")
            ->whereRaw('NOT EXISTS (SELECT 1 FROM lbmst_clabitems c WHERE c.clabitem_group = d.clabitem_id)')
            ->whereRaw("SUBSTR(TRIM(b.clabitem_desc), 1, 1) <> '*'")
            ->orderBy('d.checkup_dtl')
            ->get(['b.clabitem_desc', 'd.lab_result']);

        $kosong = $itemList
            ->filter(fn($row) => trim((string) ($row->lab_result ?? '')) === '')
            ->map(fn($row) => ltrim(trim((string) $row->clabitem_desc), '- '))
            ->values()
            ->all();

        return [$itemList->count(), $kosong];
    }

    /* =======================
     | TTD-E DOKTER PENANGGUNG JAWAB (perwakilan) — petugas lab memilih dokter PJ paket ini; tersimpan
     | dr_penanggung_jawab_id + _nama. Belum dipilih → dokter aktif pertama Poli Laboratorium (perilaku lama).
     * ======================= */
    protected function rules(): array
    {
        return ['kodeDokterPenanggungJawab' => 'required|string|max:20'];
    }

    protected function messages(): array
    {
        return ['kodeDokterPenanggungJawab.required' => ':attribute wajib dipilih.'];
    }

    protected function validationAttributes(): array
    {
        return ['kodeDokterPenanggungJawab' => 'Dokter penanggung jawab'];
    }

    public function daftarDokterPenanggungJawab(): \Illuminate\Support\Collection
    {
        return PenanggungJawabPenunjang::daftarDokter(PenanggungJawabPenunjang::POLI_LABORATORIUM);
    }

    /**
     * Simpan Hasil (C → H) TIDAK langsung menyimpan: dialog TTD-E dibuka dulu (pola TTD perwakilan
     * Telaah apotek). Petugas lab memilih dokter penanggung jawab → hasil disimpan, divalidasi atas
     * nama petugas, dan di-TTD-E atas nama dokter itu dalam SATU transaksi → hasil terkunci.
     */
    private function bukaDialogTtdSimpanHasil(): void
    {
        $this->resetValidation();
        $daftarDokter = $this->daftarDokterPenanggungJawab();
        $this->kodeDokterPenanggungJawab = $daftarDokter->count() === 1 ? (string) $daftarDokter->first()->dr_id : null;
        $this->dispatch('open-modal', name: 'lab-ttd-dokter-penanggung-jawab');
    }

    public function tutupTtdDokterPenanggungJawab(): void
    {
        $this->dispatch('close-modal', name: 'lab-ttd-dokter-penanggung-jawab');
        $this->reset('kodeDokterPenanggungJawab');
    }

    public function simpanHasilDenganTtd(): void
    {
        if (!$this->isAllowedRole()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses.');
            return;
        }
        $this->validate();
        $dokter = $this->daftarDokterPenanggungJawab()->firstWhere('dr_id', $this->kodeDokterPenanggungJawab);
        if (!$dokter) {
            $this->addError('kodeDokterPenanggungJawab', 'Dokter tidak ada di daftar dokter Laboratorium aktif.');
            return;
        }

        try {
            DB::transaction(function () use ($dokter) {
                $hdr = DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->lockForUpdate()->first();

                if (!$hdr || $hdr->checkup_status !== 'C') {
                    throw new \RuntimeException('Status sudah berubah, silakan refresh.');
                }

                $updateData = [
                    'checkup_status' => 'H',
                    // Validator hasil = petugas yang menekan TTD-E (kode dipakai SATUSEHAT sebagai performer).
                    'ttd_validasi_nama' => auth()->user()->myuser_name,
                    'ttd_validasi_kode' => auth()->user()->myuser_code,
                    'ttd_validasi_waktu' => DB::raw('SYSDATE'),
                    // Dokter penanggung jawab = TTD-E perwakilan (cetak + SATUSEHAT DiagnosticReport).
                    'dr_penanggung_jawab_id' => $dokter->dr_id,
                    'dr_penanggung_jawab_nama' => $dokter->dr_name,
                ];

                // Set waktu_masuk_pelayanan dari checkup_date jika belum ada
                if (empty($hdr->waktu_masuk_pelayanan)) {
                    $updateData['waktu_masuk_pelayanan'] = DB::raw("TO_DATE(TO_CHAR(checkup_date,'dd/mm/yyyy hh24:mi:ss'),'dd/mm/yyyy hh24:mi:ss')");
                }

                // Set waktu_selesai_pelayanan
                if (empty($hdr->waktu_selesai_pelayanan)) {
                    $updateData['waktu_selesai_pelayanan'] = DB::raw('SYSDATE');
                }

                DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->update($updateData);
                $this->logKeParent((string) $hdr->status_rjri, $hdr->ref_no,
                    "Simpan Hasil Lab + TTD-E Dokter PJ {$dokter->dr_name} (checkup {$this->checkupNo}), diwakilkan " . auth()->user()->myuser_name);
            });

            $this->tutupTtdDokterPenanggungJawab();
            $this->loadHeader();
            $this->dispatch('refresh-after-lab.saved');
            $this->dispatch('toast', type: 'success', message: "Hasil LAB tersimpan & di-TTD-E atas nama {$dokter->dr_name}.");

            // SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): hasil lab selesai → kirim paket lab kunjungan RJ / UGD / RI.
            if (strtoupper((string) ($this->headerData['status_rjri'] ?? '')) === 'RJ'
                && !AntreanSatuSehat::jadwalkanPemicuRj((string) ($this->headerData['ref_no'] ?? ''), 'hasil-lab')) {
                $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis lab ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
            }
            if (strtoupper((string) ($this->headerData['status_rjri'] ?? '')) === 'UGD'
                && !AntreanSatuSehat::jadwalkanPemicuUgd((string) ($this->headerData['ref_no'] ?? ''), 'hasil-lab')) {
                $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis lab ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
            }
            if (strtoupper((string) ($this->headerData['status_rjri'] ?? '')) === 'RI'
                && !AntreanSatuSehat::jadwalkanPemicuRi((string) ($this->headerData['ref_no'] ?? ''), 'hasil-lab')) {
                $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis lab ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /**
     * Buka Kunci (revisi) — hanya Manager ke atas (permission penunjang.laborat.bukaKunci). Hasil kembali
     * ke status Proses (C) supaya bisa diperbaiki; TTD-E dokter & validator dicabut. TTD lama dicatat di
     * log kunjungan induk (userLogs, kategori MR) — itu riwayatnya. Simpan Hasil berikutnya = TTD-E baru.
     */
    public function bukaKunciHasilLab(): void
    {
        if (!auth()->user()?->can('penunjang.laborat.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Buka kunci hanya untuk Manager ke atas.');
            return;
        }

        try {
            DB::transaction(function () {
                $hdr = DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->lockForUpdate()->first();
                if (!$hdr || $hdr->checkup_status !== 'H') {
                    throw new \RuntimeException('Hanya hasil yang sudah Selesai yang bisa dibuka kuncinya.');
                }

                DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->update([
                    'checkup_status' => 'C',
                    'ttd_validasi_nama' => null,
                    'ttd_validasi_kode' => null,
                    'ttd_validasi_waktu' => null,
                    'dr_penanggung_jawab_id' => null,
                    'dr_penanggung_jawab_nama' => null,
                ]);
                $ttdLama = trim((string) ($hdr->dr_penanggung_jawab_nama ?? '')) ?: 'belum ada';
                $validasiLama = trim((string) ($hdr->ttd_validasi_nama ?? '')) ?: '-';
                $this->logKeParent((string) $hdr->status_rjri, $hdr->ref_no,
                    "Buka Kunci Hasil Lab (checkup {$this->checkupNo}) — TTD-E lama: {$ttdLama}, validasi {$validasiLama} — dibuka " . auth()->user()->myuser_name);
            });

            $this->loadHeader();
            $this->dispatch('refresh-after-lab.saved');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka. Perbaiki hasil lalu Simpan Hasil & TTD-E ulang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal buka kunci: ' . $e->getMessage());
        }
    }

    /** $tetapSimpan = true dari dialog konfirmasi "sebagian hasil kosong". */
    public function updateCheckupStatus(string $status, bool $tetapSimpan = false): void
    {
        if (!$this->isAllowedRole()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses.');
            return;
        }

        $currentStatus = $this->headerData['checkup_status'] ?? '';

        // -- Proses Administrasi (P -> C) --
        if ($status === 'C') {
            if ($currentStatus === 'F') {
                $this->dispatch('toast', type: 'error', message: 'Data pasien sudah dibatalkan, tidak dapat melanjutkan.');
                return;
            }

            if ($currentStatus !== 'P') {
                $this->dispatch('toast', type: 'error', message: 'Data pasien sudah tersimpan.');
                return;
            }

            try {
                DB::transaction(function () {
                    $hdr = DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->lockForUpdate()->first();

                    if (!$hdr || $hdr->checkup_status !== 'P') {
                        throw new \RuntimeException('Status sudah berubah, silakan refresh.');
                    }

                    $statusRjri = strtoupper($hdr->status_rjri ?? '');
                    $refNo = $hdr->ref_no;
                    $checkupDate = $hdr->checkup_date;

                    // Hitung total biaya lab (pemeriksaan + luar + obat)
                    $totalCheckup = (int) DB::table('lbtxn_checkupdtls')->where('checkup_no', $this->checkupNo)->sum('price');

                    $totalCheckupOut = (int) DB::table('lbtxn_checkupoutdtls')->where('checkup_no', $this->checkupNo)->sum('labout_price');

                    $totalBahanAlat = (int) DB::table('lbtxn_checkupobats')->where('checkup_no', $this->checkupNo)->selectRaw('NVL(SUM(NVL(price, 0) * NVL(qty, 0)), 0) as total')->value('total');

                    $totalLabPrice = $totalCheckup + $totalCheckupOut + $totalBahanAlat;

                    $labDesc = 'CHECKUP PERTANGGAL ' . $checkupDate . ' /NO CHECKUP ' . $this->checkupNo;

                    // Insert biaya lab ke tabel transaksi sesuai layanan (RJ/UGD/RI)
                    if ($statusRjri === 'RJ' && $refNo) {
                        $dtlNo = DB::scalar('SELECT NVL(MAX(lab_dtl) + 1, 1) FROM rstxn_rjlabs');
                        DB::table('rstxn_rjlabs')->insert([
                            'lab_desc' => $labDesc,
                            'lab_dtl' => $dtlNo,
                            'lab_price' => $totalLabPrice,
                            'rj_no' => $refNo,
                            'checkup_no' => $this->checkupNo,
                        ]);
                    } elseif ($statusRjri === 'UGD' && $refNo) {
                        $dtlNo = DB::scalar('SELECT NVL(MAX(lab_dtl) + 1, 1) FROM rstxn_ugdlabs');
                        DB::table('rstxn_ugdlabs')->insert([
                            'lab_desc' => $labDesc,
                            'lab_dtl' => $dtlNo,
                            'lab_price' => $totalLabPrice,
                            'rj_no' => $refNo,
                            'checkup_no' => $this->checkupNo,
                        ]);
                    } elseif ($statusRjri === 'RI' && $refNo) {
                        $dtlNo = DB::scalar('SELECT NVL(MAX(lab_dtl) + 1, 1) FROM rstxn_rilabs');
                        DB::table('rstxn_rilabs')->insert([
                            'lab_desc' => $labDesc,
                            'lab_dtl' => $dtlNo,
                            'lab_price' => $totalLabPrice,
                            'rihdr_no' => $refNo,
                            'checkup_no' => $this->checkupNo,
                            'lab_date' => $checkupDate,
                        ]);
                    }

                    // Update header: status, emp_id, waktu_masuk
                    $updateData = ['checkup_status' => 'C'];

                    if (empty($hdr->emp_id)) {
                        $authEmpId = auth()->user()->emp_id ?? null;
                        if (!$authEmpId) {
                            throw new \RuntimeException('EMP ID belum diisi di profil user Anda. Hubungi administrator.');
                        }
                        $updateData['emp_id'] = $authEmpId;
                    }

                    if (empty($hdr->waktu_masuk_pelayanan)) {
                        $updateData['waktu_masuk_pelayanan'] = DB::raw('SYSDATE');
                    }

                    DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->update($updateData);
                });

                $this->loadHeader();
                $this->loadCounts();
                $this->loadSums();
                $this->dispatch('refresh-after-lab.saved');
                $regName = $this->headerData['reg_name'] ?? '';
                $this->dispatch('toast', type: 'success', message: "Data Pasien {$regName} sudah tersimpan.");
            } catch (\RuntimeException $e) {
                $this->dispatch('toast', type: 'error', message: $e->getMessage());
            } catch (\Exception $e) {
                $this->dispatch('toast', type: 'error', message: 'Gagal memproses: ' . $e->getMessage());
            }

            return;
        }

        // -- Selesai Hasil Lab (C -> H) --
        if ($status === 'H') {
            if ($currentStatus === 'H') {
                $this->dispatch('toast', type: 'error', message: 'Hasil LAB sudah tersimpan.');
                return;
            }

            if ($currentStatus !== 'C') {
                $this->dispatch('toast', type: 'error', message: 'Status harus Proses sebelum bisa diselesaikan.');
                return;
            }

            // Validasi emp_id harus terisi
            $empId = DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->value('emp_id');

            if (empty($empId)) {
                $this->dispatch('toast', type: 'error', message: 'Kolom pemeriksa masih kosong. Pastikan EMP ID sudah diisi di profil user, lalu proses ulang pemeriksaan.');
                return;
            }

            // Hasil kosong: semua kosong → ditolak; sebagian kosong → konfirmasi dulu (parameter paket seperti
            // LED/P-LCC memang sering tidak dikerjakan, jadi tidak diwajibkan).
            [$jumlahItem, $kosong] = $this->periksaHasilKosong();
            if ($jumlahItem > 0 && count($kosong) === $jumlahItem) {
                $this->dispatch('toast', type: 'error', message: 'Belum ada hasil yang diisi. Isi hasil pemeriksaan dulu sebelum Simpan Hasil Laboratorium.');
                return;
            }
            if ($kosong !== [] && !$tetapSimpan) {
                $this->itemHasilKosong = $kosong;
                $this->dispatch('open-modal', name: 'konfirmasi-hasil-kosong');
                return;
            }
            $this->itemHasilKosong = [];
            $this->dispatch('close-modal', name: 'konfirmasi-hasil-kosong');
            $this->bukaDialogTtdSimpanHasil();

            return;
        }
    }

    /* =======================
     | BATALKAN TRANSAKSI (H/C -> F)
     * ======================= */
    public function batalkanTransaksi(): void
    {
        if (!$this->isAllowedBatal()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak membatalkan transaksi ini.');
            return;
        }

        $currentStatus = $this->headerData['checkup_status'] ?? '';

        // Sudah dibatalkan
        if ($currentStatus === 'F') {
            $this->dispatch('toast', type: 'error', message: 'Transaksi sudah dibatalkan.');
            return;
        }

        // Hanya bisa batal dari H atau C
        if (!in_array($currentStatus, ['H', 'C'])) {
            $this->dispatch('toast', type: 'error', message: 'Transaksi tidak bisa dibatalkan dari status ini.');
            return;
        }

        try {
            DB::transaction(function () {
                $hdr = DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->lockForUpdate()->first();

                if (!$hdr) {
                    throw new \RuntimeException('Data tidak ditemukan.');
                }

                if ($hdr->checkup_status === 'F') {
                    throw new \RuntimeException('Transaksi sudah dibatalkan.');
                }

                $statusRjri = strtoupper($hdr->status_rjri ?? '');
                $refNo = $hdr->ref_no;

                // Cek status transaksi induk (RJ/UGD/RI)
                if ($statusRjri === 'RJ' && $refNo) {
                    $rjStatus = DB::table('rstxn_rjhdrs')->where('rj_no', $refNo)->value('rj_status');
                    if ($rjStatus === 'L') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RJ sudah ditutup.');
                    }
                    if ($rjStatus === 'F') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RJ sudah dibatalkan.');
                    }
                    if ($rjStatus === 'I') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RJ ditransfer ke UGD.');
                    }
                    // Hapus biaya lab dari RJ
                    DB::table('rstxn_rjlabs')->where('checkup_no', $this->checkupNo)->delete();
                } elseif ($statusRjri === 'UGD' && $refNo) {
                    $ugdStatus = DB::table('rstxn_ugdhdrs')->where('rj_no', $refNo)->value('rj_status');
                    if ($ugdStatus === 'L') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi UGD sudah ditutup.');
                    }
                    if ($ugdStatus === 'F') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi UGD sudah dibatalkan.');
                    }
                    if ($ugdStatus === 'I') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi UGD ditransfer ke rawat inap.');
                    }
                    // Hapus biaya lab dari UGD
                    DB::table('rstxn_ugdlabs')->where('checkup_no', $this->checkupNo)->delete();
                } elseif ($statusRjri === 'RI' && $refNo) {
                    $riStatus = DB::table('rstxn_rihdrs')->where('rihdr_no', $refNo)->value('ri_status');
                    if ($riStatus === 'P') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RI sudah ditutup.');
                    }
                    // Hapus biaya lab dari RI
                    DB::table('rstxn_rilabs')->where('checkup_no', $this->checkupNo)->delete();
                }

                // Reset status lab ke P, hapus waktu pelayanan
                DB::table('lbtxn_checkuphdrs')
                    ->where('checkup_no', $this->checkupNo)
                    ->update([
                        'checkup_status' => 'P',
                        'waktu_masuk_pelayanan' => null,
                        'waktu_selesai_pelayanan' => null,
                        'ttd_validasi_nama' => null,
                        'ttd_validasi_kode' => null,
                        'ttd_validasi_waktu' => null,
                        'dr_penanggung_jawab_id' => null,
                        'dr_penanggung_jawab_nama' => null,
                    ]);

                $this->logKeParent($statusRjri, $refNo, 'Batal Transaksi Lab (checkup ' . $this->checkupNo . ')');
            });

            $this->loadHeader();
            $this->loadCounts();
            $this->loadSums();
            $this->dispatch('refresh-after-lab.saved');
            $this->dispatch('toast', type: 'success', message: 'Transaksi berhasil dibatalkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membatalkan: ' . $e->getMessage());
        }
    }

    /* Batal PENDAFTARAN lab dari status P (Terdaftar) -> F (Dibatalkan).
       Beda dari batalkanTransaksi() yang rollback H/C -> P: di status P belum ada
       biaya lab yang di-post ke transaksi induk (RJ/UGD/RI), jadi cukup set F. */
    public function batalkanPendaftaran(): void
    {
        if (!$this->isAllowedBatal()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak membatalkan transaksi ini.');
            return;
        }

        $currentStatus = $this->headerData['checkup_status'] ?? '';
        if ($currentStatus !== 'P') {
            $this->dispatch('toast', type: 'error', message: 'Hanya pendaftaran berstatus Terdaftar yang bisa dibatalkan di sini.');
            return;
        }

        try {
            DB::transaction(function () {
                $hdr = DB::table('lbtxn_checkuphdrs')->where('checkup_no', $this->checkupNo)->lockForUpdate()->first();

                if (!$hdr) {
                    throw new \RuntimeException('Data tidak ditemukan.');
                }
                if ($hdr->checkup_status !== 'P') {
                    throw new \RuntimeException('Status sudah berubah, silakan refresh.');
                }

                $statusRjri = strtoupper($hdr->status_rjri ?? '');
                $refNo = $hdr->ref_no;

                // Cek status transaksi induk (RJ/UGD/RI) — tidak boleh batal bila induk
                // sudah pulang/ditutup (L / RI:P), dibatalkan (F), atau transfer ke RI (I).
                if ($statusRjri === 'RJ' && $refNo) {
                    $rjStatus = DB::table('rstxn_rjhdrs')->where('rj_no', $refNo)->value('rj_status');
                    if ($rjStatus === 'L') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RJ sudah ditutup.');
                    }
                    if ($rjStatus === 'F') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RJ sudah dibatalkan.');
                    }
                    if ($rjStatus === 'I') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RJ ditransfer ke UGD.');
                    }
                } elseif ($statusRjri === 'UGD' && $refNo) {
                    $ugdStatus = DB::table('rstxn_ugdhdrs')->where('rj_no', $refNo)->value('rj_status');
                    if ($ugdStatus === 'L') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi UGD sudah ditutup.');
                    }
                    if ($ugdStatus === 'F') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi UGD sudah dibatalkan.');
                    }
                    if ($ugdStatus === 'I') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi UGD ditransfer ke rawat inap.');
                    }
                } elseif ($statusRjri === 'RI' && $refNo) {
                    $riStatus = DB::table('rstxn_rihdrs')->where('rihdr_no', $refNo)->value('ri_status');
                    if ($riStatus === 'P') {
                        throw new \RuntimeException('Tidak bisa membatalkan, transaksi RI sudah ditutup.');
                    }
                }

                DB::table('lbtxn_checkuphdrs')
                    ->where('checkup_no', $this->checkupNo)
                    ->update([
                        'checkup_status' => 'F',
                        'waktu_masuk_pelayanan' => null,
                        'waktu_selesai_pelayanan' => null,
                    ]);

                $this->logKeParent($statusRjri, $refNo, 'Batal Pendaftaran Lab (checkup ' . $this->checkupNo . ')');
            });

            $this->loadHeader();
            $this->loadCounts();
            $this->loadSums();
            $this->dispatch('refresh-after-lab.saved');
            $this->dispatch('toast', type: 'success', message: 'Pendaftaran lab dibatalkan.');

            // SATUSEHAT: paket ini pernah terkirim (Batal Transaksi H→P lalu Batal Pendaftaran) → laporannya dicabut
            // lewat antrean (LabRj: SR revoked, DR/Observation/Specimen entered-in-error).
            if (strtoupper((string) ($this->headerData['status_rjri'] ?? '')) === 'RJ'
                && (app(LabRj::class)->statusPaketList([$this->checkupNo])[trim((string) $this->checkupNo)]['kode'] ?? '') === 'perluBatal'
                && !AntreanSatuSehat::jadwalkanPemicuRj((string) ($this->headerData['ref_no'] ?? ''), 'hasil-lab')) {
                $this->dispatch('toast', type: 'warning', message: 'Pembatalan lab di SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tab Capaian SATUSEHAT.', title: 'SATUSEHAT');
            }
            if (strtoupper((string) ($this->headerData['status_rjri'] ?? '')) === 'UGD'
                && (app(LabUgd::class)->statusPaketList([$this->checkupNo])[trim((string) $this->checkupNo)]['kode'] ?? '') === 'perluBatal'
                && !AntreanSatuSehat::jadwalkanPemicuUgd((string) ($this->headerData['ref_no'] ?? ''), 'hasil-lab')) {
                $this->dispatch('toast', type: 'warning', message: 'Pembatalan lab di SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal UGD.', title: 'SATUSEHAT');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membatalkan: ' . $e->getMessage());
        }
    }

    /* =======================
     | CETAK HASIL LABORATORIUM
     * ======================= */
    public function cetakHasilLab(): mixed
    {
        if (empty($this->checkupNo)) {
            return null;
        }

        $header = collect(
            DB::select(
                "
                SELECT DISTINCT a.emp_id, a.checkup_no,
                       to_char(checkup_date,'dd/mm/yyyy hh24:mi:ss') AS checkup_date,
                       a.reg_no, reg_name, a.dr_id, dr_name,
                       sex, birth_date, c.address, emp_name,
                       CASE a.status_rjri
                           WHEN 'RJ' THEN (SELECT nobooking FROM rstxn_rjhdrs WHERE rj_no = a.ref_no)
                           WHEN 'UGD' THEN (SELECT nobooking FROM rstxn_ugdhdrs WHERE rj_no = a.ref_no)
                           WHEN 'RI' THEN (SELECT nobooking FROM rstxn_rihdrs WHERE rihdr_no = a.ref_no)
                       END AS no_booking,
                       CASE a.status_rjri
                           WHEN 'RJ' THEN (SELECT to_char(rj_date,'dd/mm/yyyy hh24:mi:ss') FROM rstxn_rjhdrs WHERE rj_no = a.ref_no)
                           WHEN 'UGD' THEN (SELECT to_char(rj_date,'dd/mm/yyyy hh24:mi:ss') FROM rstxn_ugdhdrs WHERE rj_no = a.ref_no)
                           WHEN 'RI' THEN (SELECT to_char(entry_date,'dd/mm/yyyy hh24:mi:ss') FROM rstxn_rihdrs WHERE rihdr_no = a.ref_no)
                       END AS tgl_pelayanan,
                       waktu_selesai_pelayanan, checkup_kesimpulan
                FROM lbtxn_checkuphdrs a
                JOIN rsmst_pasiens c ON a.reg_no = c.reg_no
                JOIN rsmst_doctors f ON a.dr_id = f.dr_id
                LEFT JOIN immst_employers g ON a.emp_id = g.emp_id
                WHERE a.checkup_no = :cno
            ",
                ['cno' => $this->checkupNo],
            ),
        )->first();

        if (!$header) {
            $this->dispatch('toast', type: 'error', message: 'Data pemeriksaan tidak ditemukan.');
            return null;
        }

        $txn = DB::select(
            "
            SELECT b.clabitem_id, clabitem_desc, clab_desc, app_seq, item_seq,
                   lab_result, unit_desc, unit_convert, item_code,
                   normal_f, normal_m, high_limit_m, high_limit_f,
                   low_limit_m, low_limit_f, lowhigh_status, lab_result_status,
                   sex, a.dr_id, dr_name, a.emp_id, emp_name
            FROM lbtxn_checkuphdrs a
            JOIN lbtxn_checkupdtls b ON a.checkup_no = b.checkup_no
            JOIN rsmst_pasiens c ON a.reg_no = c.reg_no
            JOIN lbmst_clabitems d ON b.clabitem_id = d.clabitem_id
            JOIN lbmst_clabs e ON d.clab_id = e.clab_id
            JOIN rsmst_doctors f ON a.dr_id = f.dr_id
            LEFT JOIN immst_employers g ON a.emp_id = g.emp_id
            WHERE a.checkup_no = :cno
              AND nvl(hidden_status,'N') = 'N'
            ORDER BY app_seq, item_seq, clabitem_desc
        ",
            ['cno' => $this->checkupNo],
        );

        $txnLuar = DB::select(
            "
            SELECT ('  ' || labout_desc) AS labout_desc, labout_result, labout_normal
            FROM lbtxn_checkuphdrs a
            JOIN lbtxn_checkupoutdtls b ON a.checkup_no = b.checkup_no
            WHERE a.checkup_no = :cno
            ORDER BY labout_dtl, labout_desc
        ",
            ['cno' => $this->checkupNo],
        );

        $pdf = Pdf::loadView('pages.components.rekam-medis.penunjang.laboratorium-display.laboratorium-display-print', compact('header', 'txn', 'txnLuar'))->setPaper('a4', 'portrait');

        return response()->streamDownload(fn() => print $pdf->output(), 'hasil-laboratorium-' . $this->checkupNo . '.pdf');
    }

    /* Cetak Etiket (download PDF) — trigger sibling <cetak-etiket> page-level
     via global event. Pakai No. Registrasi pasien yang sedang dibuka. */
    public function cetakEtiket(): void
    {
        $regNo = $this->headerData['reg_no'] ?? '';
        if (trim($regNo) === '') {
            $this->dispatch('toast', type: 'error', message: 'Data pasien belum termuat.');
            return;
        }
        $this->dispatch('cetak-etiket.open', regNo: $regNo);
    }

    /* Auto-Print Etiket (silent) via sirus-print-agent.exe — trigger sibling
     <cetak-etiket-auto> page-level via global event ke printer "etiket". */
    public function autoPrintEtiket(): void
    {
        $regNo = $this->headerData['reg_no'] ?? '';
        if (trim($regNo) === '') {
            $this->dispatch('toast', type: 'error', message: 'Data pasien belum termuat.');
            return;
        }
        $this->dispatch('cetak-etiket-auto.print', regNo: $regNo);
    }

    /* =======================
     | HAK AKSES — diatur di Role Control (aksi khusus "prosesStatus")
     * ======================= */
    private function isAllowedRole(): bool
    {
        return (bool) auth()->user()?->can('penunjang.laborat.prosesStatus');
    }

    /* Batal transaksi = eskalasi ke atasan (operator Lab tidak boleh batal sendiri).
       Daftar yang berhak diatur di Role Control (aksi khusus "batal"). */
    private function isAllowedBatal(): bool
    {
        return (bool) auth()->user()?->can('penunjang.laborat.batal');
    }
};
?>

<div>
    {{-- Modal Lab Actions --}}
    <x-modal name="lab-actions" size="full" height="full" focusable>
        <div class="flex flex-col h-full" wire:key="{{ $this->renderKey('lab-actions-modal', [$checkupNo ?: 'empty']) }}">

            {{-- MODAL HEADER --}}
            <x-modul-dokumen.header judul="Transaksi Laboratorium" tutup="closeActions"
                ikon="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2">
                No. Checkup: <span class="font-mono font-medium">{{ $checkupNo }}</span>
                <x-slot:badge>
                    @if (!empty($headerData))
                        @php
                            $st = $headerData['checkup_status'] ?? '';
                            $stText = match ($st) {
                                'H' => 'Selesai',
                                'C' => 'Proses',
                                'P' => 'Terdaftar',
                                'F' => 'Batal',
                                default => '-',
                            };
                            $stVariant = match ($st) {
                                'H' => 'success',
                                'C' => 'warning',
                                'F' => 'danger',
                                default => 'gray',
                            };
                        @endphp
                        <x-badge :variant="$stVariant">{{ $stText }}</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- Ringkasan biaya (dulu di tengah header lama) --}}
            <div class="flex flex-wrap items-center gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                <div
                    class="w-full p-2 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">
                    <div class="flex items-center gap-3">

                        {{-- Grid biaya --}}
                        <div class="grid flex-1 grid-cols-3 gap-1.5">
                            @foreach ([['label' => 'Pemeriksaan', 'value' => $sumPemeriksaan], ['label' => 'Pemeriksaan Luar', 'value' => $sumPemeriksaanLuar], ['label' => 'Obat dan Bahan', 'value' => $sumObat]] as $item)
                                <div
                                    class="px-2.5 py-1.5 bg-canvas border border-hairline rounded-xl dark:bg-gray-900 dark:border-gray-700">
                                    <p class="text-xs text-muted dark:text-gray-400 mb-0.5 truncate">
                                        {{ $item['label'] }}</p>
                                    <p class="text-sm font-semibold text-ink dark:text-gray-200 tabular-nums">
                                        Rp {{ number_format($item['value']) }}
                                    </p>
                                </div>
                            @endforeach
                        </div>

                        {{-- Total Tagihan --}}
                        <div
                            class="flex-shrink-0 px-5 py-3 text-right border rounded-2xl bg-brand-green/10 dark:bg-brand-lime/10 border-brand-green/20 dark:border-brand-lime/20">
                            <p
                                class="mb-1 text-xs font-medium tracking-wide uppercase text-brand-green dark:text-brand-lime whitespace-nowrap">
                                Total Tagihan
                            </p>
                            <p class="text-2xl font-bold text-ink dark:text-white tabular-nums whitespace-nowrap">
                                Rp {{ number_format($sumTotal) }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    <div class="grid grid-cols-1 gap-3">

                        {{-- Display Pasien --}}
                        <div>
                            <livewire:pages::transaksi.penunjang.laborat.display-pasien-laborat.display-pasien-laborat
                                :checkupNo="$checkupNo" wire:key="display-pasien-laborat-{{ $checkupNo }}" />
                        </div>

                        {{-- SUB-TAB --}}
                        <div x-data="{ tab: @entangle('activeTab') }"
                            class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                            <x-tabs variant="underline" class="flex-wrap p-2">
                                @foreach ($EmrMenuLab as $menu)
                                    <x-tab active-expr="tab === '{{ $menu['ermMenuId'] }}'"
                                        x-on:click="tab = '{{ $menu['ermMenuId'] }}'">
                                        {{ $menu['ermMenuName'] }}
                                        @php
                                            $count = match ($menu['ermMenuId']) {
                                                'PemeriksaanLab' => $countDtl,
                                                'PemeriksaanLuar' => $countOutDtl,
                                                'Obat' => $countObat,
                                                default => 0,
                                            };
                                        @endphp
                                        @if ($count > 0)
                                            <span
                                                class="ml-1 px-1.5 py-0.5 text-xs rounded-full bg-brand-green/20 text-brand-green">{{ $count }}</span>
                                        @endif
                                    </x-tab>
                                @endforeach
                            </x-tabs>

                            <div class="p-4 min-h-[300px]">

                                {{-- TAB 1: PEMERIKSAAN LAB --}}
                                <div x-show="tab === 'PemeriksaanLab'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    @php
                                        $labStatus = $headerData['checkup_status'] ?? 'P';
                                        // P = administrasi (bisa tambah/hapus item, tidak bisa input hasil)
                                        // C = proses (bisa input hasil, tidak bisa tambah/hapus item)
                                        // H = selesai (semua terkunci)
                                    @endphp
                                    <livewire:pages::transaksi.penunjang.laborat.pemeriksaan-laborat :checkupNo="$checkupNo"
                                        :sex="$headerData['sex'] ?? 'L'" :labStatus="$labStatus"
                                        wire:key="tab-pemeriksaan-laborat-{{ $checkupNo }}" />

                                    {{-- TTD-E hasil (pola status TTD modul dokumen, selaras Hasil Bacaan radiologi):
                                         Proses → Belum TTD (TTD-E lewat dialog Simpan Hasil); Selesai → terkunci,
                                         Buka Kunci hanya Manager ke atas. --}}
                                    @if (in_array($labStatus, ['C', 'H'], true))
                                        <div class="p-3 mt-4 space-y-1.5 border rounded-xl border-hairline bg-surface-soft dark:border-gray-700 dark:bg-gray-800/40">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="text-xs font-medium text-muted dark:text-gray-400">TTD-E Dokter Penanggung Jawab</span>
                                                @if ($labStatus === 'H')
                                                    <span class="inline-flex items-center gap-1 text-xs text-amber-700 dark:text-amber-400"><x-ikon nama="kunci" ukuran="w-3.5 h-3.5" /> Terkunci</span>
                                                @endif
                                            </div>
                                            @if ($labStatus === 'H' && !empty($headerData['dr_penanggung_jawab_id']))
                                                <p class="text-sm"><x-modul-dokumen.status-ttd :nama="$headerData['dr_penanggung_jawab_nama']" /></p>
                                                @if (!empty($headerData['ttd_validasi_nama']))
                                                    <p class="text-xs text-muted dark:text-gray-400">diwakilkan / validasi {{ $headerData['ttd_validasi_nama'] }} · {{ $headerData['ttd_validasi_waktu'] }}</p>
                                                @endif
                                            @elseif ($labStatus === 'H')
                                                <p class="text-sm italic text-muted dark:text-gray-400">Data lama tanpa TTD-E (cetak memakai dokter Laboratorium bawaan)</p>
                                            @else
                                                <p class="text-sm"><x-modul-dokumen.status-ttd nama="" /></p>
                                                <p class="text-xs text-muted dark:text-gray-400">TTD-E dilakukan saat klik <span class="font-semibold">Simpan Hasil Laboratorium</span>.</p>
                                            @endif
                                            @if ($labStatus === 'H')
                                                @can('penunjang.laborat.bukaKunci')
                                                    <x-confirm-button variant="warning-soft" action="bukaKunciHasilLab()" title="Buka Kunci Hasil Lab"
                                                        message="Buka kunci hasil ini? Status kembali Proses, TTD-E dokter & validasi dicabut, lalu petugas menyimpan & TTD-E ulang. Dicatat di log kunjungan."
                                                        confirmText="Ya, buka kunci" cancelText="Batal" class="text-xs">
                                                        <x-ikon nama="buka-kunci" ukuran="w-3.5 h-3.5" /> Buka Kunci
                                                    </x-confirm-button>
                                                @endcan
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                {{-- TAB 2: PEMERIKSAAN LUAR --}}
                                <div x-show="tab === 'PemeriksaanLuar'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.penunjang.laborat.pemeriksaan-luar-laborat
                                        :checkupNo="$checkupNo" :labStatus="$labStatus"
                                        wire:key="tab-pemeriksaan-luar-laborat-{{ $checkupNo }}" />
                                </div>

                                {{-- TAB 3: OBAT --}}
                                <div x-show="tab === 'Obat'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.penunjang.laborat.obat-laborat :checkupNo="$checkupNo"
                                        :labStatus="$labStatus" wire:key="tab-obat-laborat-{{ $checkupNo }}" />
                                </div>

                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- MODAL FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    @php $st = $headerData['checkup_status'] ?? ''; @endphp

                    {{-- KIRI: Tombol Batal — sendiri, terpisah dari tombol utama.
                         Hak "batal" dari Role Control (eskalasi ke atasan). P→F (batal pendaftaran) / H→P (batal transaksi). --}}
                    <div class="flex items-center gap-2">
                        @if ($st === 'P')
                            @can('penunjang.laborat.batal')
                                <span title="{{ $indukTerkunci ? $indukTerkunciAlasan : '' }}">
                                    <x-confirm-button variant="danger" action="batalkanPendaftaran()"
                                        :disabled="$indukTerkunci" title="Batalkan Pendaftaran"
                                        message="Batalkan pendaftaran laboratorium ini? Status akan menjadi Dibatalkan."
                                        confirmText="Ya, batalkan" cancelText="Batal" class="text-xs">
                                        <x-ikon nama="batalkan" />
                                        Batalkan Pendaftaran
                                    </x-confirm-button>
                                </span>
                            @endcan
                        @elseif ($st === 'H')
                            @can('penunjang.laborat.batal')
                                <span title="{{ $indukTerkunci ? $indukTerkunciAlasan : '' }}">
                                    <x-confirm-button variant="danger" action="batalkanTransaksi()"
                                        :disabled="$indukTerkunci" title="Batalkan Transaksi"
                                        message="Apakah anda ingin membatalkan transaksi ini? Data transaksi akan dihapus."
                                        confirmText="Ya, batalkan" cancelText="Batal" class="text-xs">
                                        <x-ikon nama="batalkan" />
                                        Batalkan Transaksi
                                    </x-confirm-button>
                                </span>
                            @endcan
                        @endif

                        @if ($st === 'F')
                            <span class="inline-flex items-center gap-1.5 text-sm font-medium text-error dark:text-red-400">
                                <x-ikon nama="batalkan" ukuran="w-4 h-4" />
                                Pemeriksaan ini sudah dibatalkan — tidak ada proses lanjutan.
                            </span>
                        @endif

                        {{-- Keterangan kenapa batal di-disable (status transaksi induk) --}}
                        @if ($indukTerkunci && in_array($st, ['P', 'H'], true))
                            @can('penunjang.laborat.batal')
                                <span class="inline-flex items-center gap-1 text-xs italic text-error dark:text-red-400">
                                    <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                    </svg>
                                    {{ $indukTerkunciAlasan }}
                                </span>
                            @endcan
                        @endif
                    </div>

                    {{-- KANAN: STATUS BUTTONS --}}
                    <div class="flex items-center gap-2">
                        {{-- Tombol utama --}}
                        @if ($st === 'P')
                            @can('penunjang.laborat.prosesStatus')
                            <x-primary-button type="button" wire:click="updateCheckupStatus('C')"
                                wire:loading.attr="disabled" class="text-xs">
                                <span wire:loading.remove wire:target="updateCheckupStatus('C')" class="inline-flex items-center gap-2"><x-ikon nama="proses" ukuran="w-3.5 h-3.5" /> Proses
                                    Administrasi</span>
                                <span wire:loading wire:target="updateCheckupStatus('C')"
                                    class="flex items-center gap-1.5">
                                    <x-loading /> Memproses Administrasi...
                                </span>
                            </x-primary-button>
                            @endcan
                        @elseif ($st === 'C')
                            @can('penunjang.laborat.prosesStatus')
                            <x-primary-button type="button" wire:click="updateCheckupStatus('H')"
                                wire:loading.attr="disabled" class="text-xs">
                                <span wire:loading.remove wire:target="updateCheckupStatus('H')" class="inline-flex items-center gap-2"><x-ikon nama="simpan" ukuran="w-3.5 h-3.5" /> Simpan Hasil
                                    Laboratorium</span>
                                <span wire:loading wire:target="updateCheckupStatus('H')"
                                    class="flex items-center gap-1.5">
                                    <x-loading /> Menyimpan Hasil...
                                </span>
                            </x-primary-button>
                            @endcan
                        @elseif ($st === 'H')
                            <x-badge variant="success">Sudah Selesai</x-badge>
                            <x-cetak-button wire:click="cetakHasilLab" label="Cetak Hasil Laboratorium" />
                        @endif

                        {{-- Cetak Etiket identitas pasien — tampil selama data pasien termuat.
                             Reuse sibling <cetak-etiket> & <cetak-etiket-auto> via global event. --}}
                        @if (trim($headerData['reg_no'] ?? '') !== '')
                            <x-cetak-button wire:click="cetakEtiket" label="Etiket" />

                            {{-- Print Etiket via sirus-print-agent (silent, langsung ke printer "etiket") --}}
                            <x-secondary-button type="button" wire:click="autoPrintEtiket"
                                wire:loading.attr="disabled" wire:target="autoPrintEtiket" class="text-xs"
                                title="Cetak langsung (silent) via local print agent ke printer 'etiket'">
                                <span wire:loading.remove wire:target="autoPrintEtiket"
                                    class="flex items-center gap-1">
                                    <x-ikon nama="cetak" />
                                    Print Etiket
                                </span>
                                <span wire:loading wire:target="autoPrintEtiket" class="flex items-center gap-1">
                                    <x-loading /> Mencetak...
                                </span>
                            </x-secondary-button>
                        @endif

                        <x-secondary-button type="button" wire:click="closeActions">
                            <x-ikon nama="batal" />
                            Tutup
                        </x-secondary-button>
                    </div>
                </div>
            </div>

        </div>
    </x-modal>

    {{-- ═══ MODAL: TTD-E atas nama Dokter Penanggung Jawab Lab (perwakilan) ═══ --}}
    {{-- Dialog TTD-E saat Simpan Hasil (pola TTD perwakilan Telaah apotek) --}}
    <x-modal name="lab-ttd-dokter-penanggung-jawab" size="lg" focusable>
        <div>
            <x-modul-dokumen.header judul="Simpan Hasil & TTD-E" :jalur="$headerData['status_rjri'] ?? null" tutup="tutupTtdDokterPenanggungJawab"
                ikon="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z">
                No. Lab: <span class="font-mono font-semibold">{{ $checkupNo ?: '-' }}</span>
                &middot; {{ $headerData['reg_no'] ?? '' }} &middot; {{ $headerData['reg_name'] ?? '' }}
            </x-modul-dokumen.header>

            <div class="p-6 space-y-4">
                <x-modul-dokumen.banner jenis="terkunci">
                    Setelah TTD-E, hasil terkunci. Revisi hanya lewat Buka Kunci oleh Manager ke atas.
                </x-modul-dokumen.banner>

                <div>
                    <x-input-label value="Dokter Penanggung Jawab" required />
                    <div class="mt-1">
                        <x-select-input wire:model="kodeDokterPenanggungJawab" class="w-full" :error="$errors->has('kodeDokterPenanggungJawab')">
                            <option value="">— Pilih dokter —</option>
                            @foreach ($this->daftarDokterPenanggungJawab() as $dokterLab)
                                <option value="{{ $dokterLab->dr_id }}">{{ $dokterLab->dr_name }}</option>
                            @endforeach
                        </x-select-input>
                    </div>
                    <x-input-error :messages="$errors->get('kodeDokterPenanggungJawab')" class="mt-1" />
                </div>

                <p class="text-sm">
                    <span class="text-muted dark:text-gray-400">Diwakilkan / validasi oleh:</span>
                    <span class="font-medium text-ink dark:text-gray-200">{{ auth()->user()->myuser_name ?? '-' }}</span>
                </p>

                @if (($headerData['status_rjri'] ?? '') === 'RJ')
                    <p class="text-xs text-muted dark:text-gray-400">
                        Laporan hasil lab dikirim ke SATUSEHAT atas nama dokter ini (Practitioner dari master dokter).
                    </p>
                @endif

                <div class="flex justify-end gap-2 pt-4 border-t border-hairline-soft dark:border-gray-800">
                    <x-secondary-button type="button" wire:click="tutupTtdDokterPenanggungJawab"><x-ikon nama="batal" /> Batal</x-secondary-button>
                    <x-primary-button type="button" wire:click="simpanHasilDenganTtd" wire:loading.attr="disabled" wire:target="simpanHasilDenganTtd">
                        <span wire:loading.remove wire:target="simpanHasilDenganTtd" class="flex items-center gap-1.5"><x-ikon nama="ttd" /> TTD-E &amp; Simpan Hasil</span>
                        <span wire:loading wire:target="simpanHasilDenganTtd" class="flex items-center gap-1.5"><x-loading /> Menyimpan...</span>
                    </x-primary-button>
                </div>
            </div>
        </div>
    </x-modal>

    {{-- Konfirmasi Simpan Hasil saat sebagian hasil masih kosong — header & banner standar modul dokumen --}}
    <x-modal name="konfirmasi-hasil-kosong" size="2xl" focusable>
        <x-modul-dokumen.header judul="Simpan Hasil Laboratorium" namaModal="konfirmasi-hasil-kosong"
            ikon="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z">
            No. Lab: <span class="font-mono font-semibold">{{ $checkupNo ?: '-' }}</span>
            &middot; {{ $headerData['reg_name'] ?? '' }}
            <x-slot:badge>
                <x-badge variant="warning">{{ count($itemHasilKosong) }} belum diisi</x-badge>
            </x-slot:badge>
        </x-modul-dokumen.header>

        <div class="p-6 space-y-4">
            <x-modul-dokumen.banner jenis="terkunci">
                Setelah disimpan, hasil terkunci. Pemeriksaan yang masih kosong tercetak tanpa nilai.
            </x-modul-dokumen.banner>

            <div>
                <x-input-label value="Pemeriksaan yang belum diisi" />
                <ul class="grid grid-cols-1 gap-x-6 gap-y-1 p-3 mt-1 overflow-y-auto text-sm border sm:grid-cols-2 lg:grid-cols-3 max-h-64 rounded-xl border-hairline bg-surface-soft text-body dark:bg-gray-800 dark:border-gray-700 dark:text-gray-300">
                    @foreach ($itemHasilKosong as $namaItem)
                        <li class="flex items-center gap-2">
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500 shrink-0"></span>{{ $namaItem }}
                        </li>
                    @endforeach
                </ul>
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Parameter yang memang tidak dikerjakan (mis. LED, P-LCC) boleh dibiarkan kosong.</p>
            </div>

            <div class="flex justify-end gap-2 pt-4 border-t border-hairline-soft dark:border-gray-800">
                <x-secondary-button type="button" x-on:click="$dispatch('close-modal', { name: 'konfirmasi-hasil-kosong' })"
                    class="inline-flex items-center gap-1.5">
                    {{-- ikon pensil: kembali mengisi --}}
                    <x-ikon nama="kembali" />
                    Kembali Isi Hasil
                </x-secondary-button>
                <x-primary-button type="button" wire:click="updateCheckupStatus('H', true)" wire:loading.attr="disabled"
                    wire:target="updateCheckupStatus">
                    <span wire:loading.remove wire:target="updateCheckupStatus" class="flex items-center gap-1.5">
                        {{-- ikon simpan --}}
                        <x-ikon nama="simpan" />
                        Tetap Simpan Hasil
                    </span>
                    <span wire:loading wire:target="updateCheckupStatus" class="flex items-center gap-1.5"><x-loading /> Menyimpan...</span>
                </x-primary-button>
            </div>
        </div>
    </x-modal>
</div>

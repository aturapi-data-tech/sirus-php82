<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\ResepIter;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $rjNo = null;
    /**
     * Jejak petugas administrasi terakhir + penanda termuat — bukan dokumennya.
     * Isian statusResep sendiri sudah disalin ke properti form saat open().
     */
    public array $administrasiRj = [];
    public bool $dokumenTermuat = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya jejak petugas yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->administrasiRj = $data['AdministrasiRj'] ?? [];
        $this->statusPRB = !empty($data['statusPRB']['penanggungJawab']['statusPRB']);
        $this->noSrb = (string) ($data['prb']['noSrb'] ?? '');
        $this->dokumenTermuat = true;
    }
    /** Dinyalakan dokter di E-Resep; memunculkan Cetak Salinan Resep PRB. */
    public bool $statusPRB = false;
    /** Klaim kunjungan BPJS — syarat tombol PRB BPJS (daftar SRB ke VClaim). */
    public bool $klaimBpjs = false;
    /** No. SRB yang sudah terbit, untuk label tombol PRB BPJS. */
    public string $noSrb = '';
    public array $renderVersions = [];
    public string $statusKronisHdr = 'N'; // sync dari rstxn_rjhdrs.status_kronis
    public string $statusIterHdr = 'N'; // sync dari rstxn_rjhdrs.status_iter
    /** Kunjungan pengambilan ulang resep iter (dibuat dari daftar Pasien Iter); null = bukan. */
    public ?array $statusUlanganIter = null;
    public string $rjStatus = 'A'; // sync dari rstxn_rjhdrs.rj_status — A/L/F/I
    protected array $renderAreas = ['modal'];

    // ── Sum Biaya ──
    public int $sumRsAdmin = 0;
    public int $sumRjAdmin = 0;
    public int $sumPoliPrice = 0;
    public int $sumJasaKaryawan = 0;
    public int $sumJasaDokter = 0;
    public int $sumJasaMedis = 0;
    public int $sumObat = 0;
    public int $sumLaboratorium = 0;
    public int $sumRadiologi = 0;
    public int $sumKamarOperasi = 0;
    public int $sumLainLain = 0;
    public int $sumTotalRJ = 0;

    public int $editRsAdmin = 0;
    public int $editRjAdmin = 0;
    public int $editPoliPrice = 0;

    // ── Status Resep ──
    public array $statusResep = [
        'status' => 'DITUNGGU',
        'keterangan' => '',
    ];

    // ── Sub-Tab ──
    public string $activeTabAdministrasi = 'JasaKaryawan';
    public array $EmrMenuAdministrasi = [['ermMenuId' => 'JasaKaryawan', 'ermMenuName' => 'Jasa Karyawan'], ['ermMenuId' => 'JasaDokter', 'ermMenuName' => 'Jasa Dokter'], ['ermMenuId' => 'JasaMedis', 'ermMenuName' => 'Jasa Medis'], ['ermMenuId' => 'Obat', 'ermMenuName' => 'Obat'], ['ermMenuId' => 'Laboratorium', 'ermMenuName' => 'Laboratorium'], ['ermMenuId' => 'Radiologi', 'ermMenuName' => 'Radiologi'], ['ermMenuId' => 'KamarOperasi', 'ermMenuName' => 'Tindakan Operasi'], ['ermMenuId' => 'LainLain', 'ermMenuName' => 'Lain-Lain'], ['ermMenuId' => 'Kasir', 'ermMenuName' => 'Kasir']];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    /* ===============================
     | OPEN MODAL
     =============================== */
    #[On('emr-rj.administrasi.open')]
    #[Authorize('pintu.emr-rj.administrasi.open')]
    public function openAdministrasiPasien(int $rjNo, bool $readOnly = false): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;
        $this->resetValidation();

        $data = $this->findDataRJ($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->statusResep = [
            'status' => $data['statusResep']['status'] ?? 'DITUNGGU',
            'keterangan' => $data['statusResep']['keterangan'] ?? '',
        ];

        // $readOnly = dibuka dari bulanan (view-only untuk Casemix verifikasi tagihan vs klaim).
        if ($this->checkRJStatus($rjNo) || $readOnly) {
            $this->isFormLocked = true;
        }

        $hdr = DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->select('status_kronis', 'status_iter', 'rj_status', 'klaim_id')->first();
        $this->klaimBpjs = DB::table('rsmst_klaimtypes')->where('klaim_id', $hdr->klaim_id ?? '')->value('klaim_status') === 'BPJS';
        $this->statusKronisHdr = $hdr->status_kronis ?? 'N';
        $this->statusIterHdr = $hdr->status_iter ?? 'N';
        $this->statusUlanganIter = ResepIter::statusUlangan((int) $this->rjNo);
        $this->rjStatus = $hdr->rj_status ?? 'A';

        // Auto-backfill rs_admin/rj_admin/poli_price kalau NULL (entry dari Oracle Dev 6i
        // atau historis). NULL = belum pernah di-set; 0 = user explicit set → hormati.
        // Hanya entry aktif yang di-backfill agar data historis (lunas/transfer) tidak diubah.
        if ($this->rjStatus === 'A') {
            $backfilled = $this->backfillAdminPricesIfNull($rjNo);
            if ($backfilled > 0) {
                $this->dispatch('toast', type: 'info',
                    message: "Tarif admin di-backfill dari master ({$backfilled} kolom). Periksa & sesuaikan kalau perlu.");
            }
        }

        $this->sumAll();

        $this->editRsAdmin = $this->sumRsAdmin;
        $this->editRjAdmin = $this->sumRjAdmin;
        $this->editPoliPrice = $this->sumPoliPrice;

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'emr-rj-administrasi');

        // Mode entry → kursor langsung ke pencarian Jasa Karyawan (tab pertama).
        if (!$this->isFormLocked) {
            $this->dispatch('focus-lov-jasa-karyawan');
        }
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'emr-rj-administrasi');
    }

    /* ===============================
     | BACKFILL ADMIN PRICES (NULL only)
     | Mirror logic recomputeAdminPrices() di daftar-rj-actions. Hanya isi kolom
     | yang NULL — kolom dengan nilai 0/eksplisit dihormati (asumsi: user sengaja).
     =============================== */
    private function backfillAdminPricesIfNull(int $rjNo): int
    {
        $hdr = DB::table('rstxn_rjhdrs')
            ->select('rs_admin', 'rj_admin', 'poli_price', 'dr_id', 'klaim_id', 'pass_status')
            ->where('rj_no', $rjNo)
            ->first();

        if (!$hdr) {
            return 0;
        }
        if (!is_null($hdr->rs_admin) && !is_null($hdr->rj_admin) && !is_null($hdr->poli_price)) {
            return 0;
        }

        $klaimId    = $hdr->klaim_id ?? 'UM';
        $drId       = $hdr->dr_id ?? '';
        $passStatus = $hdr->pass_status ?? 'O';
        $update     = [];

        if ($klaimId === 'KR' || empty($drId)) {
            // Kronis atau dokter kosong → semua 0
            if (is_null($hdr->rs_admin)) {
                $update['rs_admin'] = 0;
            }
            if (is_null($hdr->rj_admin)) {
                $update['rj_admin'] = 0;
            }
            if (is_null($hdr->poli_price)) {
                $update['poli_price'] = 0;
            }
        } else {
            $dokter = DB::table('rsmst_doctors')
                ->select('rs_admin', 'poli_price', 'poli_price_bpjs')
                ->where('dr_id', $drId)
                ->first();

            $klaimStatus = DB::table('rsmst_klaimtypes')
                ->where('klaim_id', $klaimId)->value('klaim_status') ?? 'UMUM';

            if (is_null($hdr->rs_admin)) {
                $update['rs_admin'] = (int) ($dokter->rs_admin ?? 0);
            }
            if (is_null($hdr->rj_admin)) {
                $update['rj_admin'] = $passStatus === 'N'
                    ? (int) (DB::table('rsmst_parameters')->where('par_id', 1)->value('par_value') ?? 0)
                    : 0;
            }
            if (is_null($hdr->poli_price)) {
                $update['poli_price'] = (int) ($klaimStatus === 'BPJS'
                    ? ($dokter->poli_price_bpjs ?? 0)
                    : ($dokter->poli_price ?? 0));
            }
        }

        if (empty($update)) {
            return 0;
        }

        DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->update($update);
        return count($update);
    }

    /* ===============================
     | SUM ALL — query langsung dari DB (bukan dari JSON agar selalu akurat)
     =============================== */
    public function sumAll(): void
    {
        if (!$this->rjNo) {
            return;
        }

        $rjNo = $this->rjNo;

        // Admin dari header
        $hdr = DB::table('rstxn_rjhdrs')->select('rs_admin', 'rj_admin', 'poli_price')->where('rj_no', $rjNo)->first();

        $this->sumRsAdmin = (int) ($hdr->rs_admin ?? 0);
        $this->sumRjAdmin = (int) ($hdr->rj_admin ?? 0);
        $this->sumPoliPrice = (int) ($hdr->poli_price ?? 0);

        $this->sumJasaKaryawan = (int) DB::table('rstxn_rjactemps')->where('rj_no', $rjNo)->sum('acte_price');
        $this->sumJasaDokter = (int) DB::table('rstxn_rjaccdocs')->where('rj_no', $rjNo)->sum('accdoc_price');
        $this->sumJasaMedis = (int) DB::table('rstxn_rjactparams')->where('rj_no', $rjNo)->sum('pact_price');
        $this->sumObat = (int) DB::table('rstxn_rjobats')->where('rj_no', $rjNo)->selectRaw('nvl(sum(qty * price), 0) as total')->value('total');
        $this->sumLaboratorium = (int) DB::table('rstxn_rjlabs')->where('rj_no', $rjNo)->sum('lab_price');
        $this->sumRadiologi = (int) DB::table('rstxn_rjrads')->where('rj_no', $rjNo)->sum('rad_price');
        // Biaya operasi hasil transfer dari modul Penunjang -> Kamar Operasi.
        $this->sumKamarOperasi = (int) DB::table('rstxn_rjoks')->where('rj_no', $rjNo)->sum('ok_price');
        $this->sumLainLain = (int) DB::table('rstxn_rjothers')->where('rj_no', $rjNo)->sum('other_price');

        $this->sumTotalRJ = $this->sumRsAdmin + $this->sumRjAdmin + $this->sumPoliPrice + $this->sumJasaKaryawan + $this->sumJasaDokter + $this->sumJasaMedis + $this->sumObat + $this->sumLaboratorium + $this->sumRadiologi + $this->sumKamarOperasi + $this->sumLainLain;
    }

    /* ===============================
     | FIND DATA — baca rs_admin, rj_admin, poli_price (read-only)
     =============================== */
    private function findData(int $rjNo): array
    {
        $data = $this->findDataRJ($rjNo) ?? [];

        $hdr = DB::table('rstxn_rjhdrs')->select('rs_admin', 'rj_admin', 'poli_price')->where('rj_no', $rjNo)->first();

        // Nilai admin di-set sekali di pendaftaran (buildAdminPricesPayload mode create)
        // dan hanya berubah lewat saveAdminPrices() (edit manual user). Di sini
        // murni TRUST DB header — tidak auto-enforce invariant agar nilai tetap
        // konsisten setelah lunas (cegah perubahan tak terduga).
        $data['rsAdmin'] = (int) ($hdr->rs_admin ?? 0);
        $data['rjAdmin'] = (int) ($hdr->rj_admin ?? 0);
        $data['poliPrice'] = (int) ($hdr->poli_price ?? 0);

        // ── Status Resep ──
        $this->statusResep = $data['statusResep'] ?? ['status' => null, 'keterangan' => ''];
        if (!isset($data['statusResep'])) {
            $data['statusResep'] = $this->statusResep;
        }

        return $data;
    }

    /* ===============================
     | SELESAI ADMINISTRASI
     =============================== */
    public function setSelesaiAdministrasiStatus(int $rjNo): void
    {
        try {
            DB::transaction(function () use ($rjNo) {
                // 1. Lock row dulu
                $this->lockRJRow($rjNo);

                // 2. Ambil data
                $data = $this->findData($rjNo);

                // 3. Guard: cegah duplikasi
                if (isset($data['AdministrasiRj'])) {
                    $this->dispatch('toast', type: 'error', message: 'Administrasi sudah tersimpan oleh ' . $data['AdministrasiRj']['userLog']);
                    return;
                }

                // 4. Patch hanya key AdministrasiRj
                $data['AdministrasiRj'] = [
                    'userLog' => auth()->user()->myuser_name,
                    'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                ];

                $this->updateJsonRJ($rjNo, $data);
                $this->muatDariDokumen($data);
            });

            $this->dispatch('toast', type: 'success', message: 'Administrasi berhasil disimpan.');
            $this->sumAll();
            // Refresh daftar parent (badge "Administrasi : ..." langsung muncul di list).
            $this->dispatch('refresh-after-rj.saved');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | STATUS RESEP — AUTO-SAVE
     =============================== */
    public function updatedStatusResepStatus(): void
    {
        $this->autoSaveStatusResep();
    }

    public function updatedStatusResepKeterangan(): void
    {
        $this->autoSaveStatusResep();
    }

    protected function autoSaveStatusResep(): void
    {
        if (!$this->rjNo || empty($this->statusResep['status'])) {
            return;
        }

        // Simpan nilai lokal sebelum findData() menimpa $this->statusResep
        $status = $this->statusResep['status'];
        $keterangan = $this->statusResep['keterangan'] ?? '';

        try {
            DB::transaction(function () use ($status, $keterangan) {
                // 1. Lock row dulu
                $this->lockRJRow($this->rjNo);

                // 2. Ambil data
                $data = $this->findData($this->rjNo);

                // 3. Patch key statusResep — pakai variable lokal karena findData() menimpa $this->statusResep
                $data['statusResep'] = [
                    'status' => $status,
                    'keterangan' => $keterangan,
                    'userLog' => auth()->user()->myuser_name,
                    'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                ];

                $this->updateJsonRJ($this->rjNo, $data);
            });

            // findData() di dalam transaksi menimpa $this->statusResep dgn nilai DB LAMA
            // (saat pertama set, key statusResep belum ada → jadi kosong) sehingga select
            // ke-reset di layar. Kembalikan ke nilai yang baru disimpan agar tampilan konsisten.
            $this->statusResep = ['status' => $status, 'keterangan' => $keterangan];

            $this->dispatch('toast', type: 'success', message: 'Status resep "' . $status . '" berhasil disimpan.');

            if (!empty($keterangan)) {
                $this->dispatch('toast', type: 'success', message: 'Keterangan "' . $keterangan . '" berhasil disimpan.');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan status resep: ' . $e->getMessage());
        }
    }

    /* ===============================
     | SAVE ADMIN PRICES (rs_admin, rj_admin, poli_price)
     =============================== */
    public function saveAdminPrices(): void
    {
        if (!$this->rjNo) {
            return;
        }

        try {
            DB::transaction(function () {
                // 1. Baca nilai terkini dengan lock
                $hdr = DB::table('rstxn_rjhdrs')->select('rs_admin', 'rj_admin', 'poli_price')->where('rj_no', $this->rjNo)->lockForUpdate()->first();

                // 2. Skip jika tidak ada perubahan
                if ((int) $hdr->rs_admin === $this->editRsAdmin && (int) $hdr->rj_admin === $this->editRjAdmin && (int) $hdr->poli_price === $this->editPoliPrice) {
                    return;
                }

                // 3. Update header
                DB::table('rstxn_rjhdrs')
                    ->where('rj_no', $this->rjNo)
                    ->update([
                        'rs_admin' => $this->editRsAdmin,
                        'rj_admin' => $this->editRjAdmin,
                        'poli_price' => $this->editPoliPrice,
                    ]);
            });

            $this->onAdministrasiUpdated();
            $this->dispatch('toast', type: 'success', message: 'Biaya admin berhasil diperbarui.');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | LISTENER — dari semua child (insertObat, removeLab, dst.)
     =============================== */
    #[On('administrasi-rj.updated')]
    public function onAdministrasiUpdated(): void
    {
        // Instance administrasi-rj yang belum memuat pasien (mis. di list pelayanan/antrian-kasir,
        // di-embed tanpa :rjNo) tak perlu proses — dan JANGAN broadcast rj.administrasi-selesai
        // dengan rjNo null (bikin TypeError di listener sibling yang bertipe int).
        if (!$this->rjNo) {
            return;
        }

        $this->sumAll();

        // Refresh status header (kronis, iter, rj_status) — dapat berubah saat obat di-edit/hapus / postTransaksi
        if ($this->rjNo) {
            $hdr = DB::table('rstxn_rjhdrs')->where('rj_no', $this->rjNo)->select('status_kronis', 'status_iter', 'rj_status')->first();
            $this->statusKronisHdr = $hdr->status_kronis ?? 'N';
            $this->statusIterHdr = $hdr->status_iter ?? 'N';
            $this->statusUlanganIter = ResepIter::statusUlangan((int) $this->rjNo);
            $this->rjStatus = $hdr->rj_status ?? 'A';
        }

        // Cek lock state — $isFormLocked binding ke disabled inputs ter-update via Livewire diff,
        // tidak perlu incrementVersion('modal') (yang sebelumnya bikin race "request already contains"
        // saat parent re-render semua child di area modal mid-tick).
        $this->isFormLocked = $this->checkRJStatus($this->rjNo);

        // Single dispatcher ke siblings (jasa-medis/jasa-dokter/jasa-karyawan/lab/radiologi/obat/lain-lain)
        // — re-check status & sync lock state. Cegah cross-talk antar sibling.
        $this->dispatch('rj.administrasi-selesai', rjNo: $this->rjNo);

        // Refresh data (3 child yg butuh re-fetch listing setelah update)
        $this->dispatch('administrasi-obat-rj.updated');
        $this->dispatch('administrasi-lain-lain-rj.updated');
        $this->dispatch('administrasi-kasir-rj.updated');
    }

    /* ===============================
     | CETAK
     =============================== */
    public function cetakKwitansi(): void
    {
        if (!$this->rjNo) {
            return;
        }
        $this->dispatch('cetak-kwitansi.open', rjNo: $this->rjNo);
    }

    public function cetakKwitansiObat(): void
    {
        if (!$this->rjNo) {
            return;
        }
        $this->dispatch('cetak-kwitansi-obat.open', rjNo: $this->rjNo, mode: 'full');
    }

    public function cetakKwitansiBpjs(): void
    {
        if (!$this->rjNo) {
            return;
        }
        // Kwitansi FULL (jasa+obat+lab+rad+…) dikurangi Obat Kronis (luar paket BPJS)
        $this->dispatch('cetak-kwitansi.open', rjNo: $this->rjNo, mode: 'bpjs');
    }

    public function cetakKwitansiObatKronis(): void
    {
        if (!$this->rjNo) {
            return;
        }
        $this->dispatch('cetak-kwitansi-obat.open', rjNo: $this->rjNo, mode: 'kronis');
    }

    public function cetakResepIter(): void
    {
        if (!$this->rjNo) {
            return;
        }
        $this->dispatch('cetak-resep-iter-rj.open', rjNo: $this->rjNo);
    }

    public function cetakSalinanResepPRB(): void
    {
        if (!$this->rjNo) {
            return;
        }
        $this->dispatch('cetak-salinan-resep-prb-rj.open', rjNo: $this->rjNo);
    }

    /** Daftar PRB ke BPJS (SRB) — modal prb-rj-actions. */
    public function openPRB(): void
    {
        if (!$this->rjNo) {
            return;
        }
        $this->dispatch('prb-rj.open', rjNo: $this->rjNo);
    }

    #[On('prb-rj.tersimpan')]
    public function segarkanNoSrb(int $rjNo): void
    {
        if ($rjNo !== $this->rjNo) {
            return;
        }
        $this->noSrb = (string) ($this->findDataRJ($rjNo)['prb']['noSrb'] ?? '');
    }

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->reset(['rjNo', 'administrasiRj', 'dokumenTermuat']);
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->activeTabAdministrasi = 'JasaKaryawan';
        $this->sumRsAdmin = $this->sumRjAdmin = $this->sumPoliPrice = 0;
        $this->sumJasaKaryawan = $this->sumJasaDokter = $this->sumJasaMedis = 0;
        $this->sumObat = $this->sumLaboratorium = $this->sumRadiologi = 0;
        $this->sumKamarOperasi = $this->sumLainLain = $this->sumTotalRJ = 0;
        $this->statusResep = ['status' => 'DITUNGGU', 'keterangan' => ''];
        $this->statusKronisHdr = 'N';
        $this->statusIterHdr = 'N';
        $this->statusUlanganIter = null;
        $this->statusPRB = false;
        $this->klaimBpjs = false;
        $this->noSrb = '';
        $this->rjStatus = 'A';
    }

    /* Buka Log Aktivitas — dispatch ke komponen log-aktivitas-rj yang sudah
       di-mount sibling di halaman pelayanan-rj (tidak mount ulang). */
    public function openLogAktivitas(int $rjNo): void
    {
        $this->dispatch('emr-rj.log-aktivitas.open', rjNo: $rjNo);
    }
};
?>

<div>
    <x-modal name="emr-rj-administrasi" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali
             (anak memuat dari prop rjNo di mount masing-masing), tutup = dihapus tanpa mount ulang. --}}
        @if ($rjNo)
        <div class="flex flex-col min-h-[calc(100vh-8rem)]" wire:key="{{ $this->renderKey('modal', [$rjNo ?? 'new']) }}">

            {{-- ═══════════ HEADER ═══════════ --}}
            <x-modul-dokumen.header judul="Administrasi Rawat Jalan"
                ikon="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                jalur="RJ" :readOnly="$isFormLocked">
                <x-slot:badge>
                    @if ($statusUlanganIter)
                        <x-badge variant="purple">Iter ke-{{ $statusUlanganIter['ulanganKe'] }} (resep iter {{ $statusUlanganIter['iterTerbanyak'] }}x)</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- Display Pasien + Total Tagihan sebaris (klik total → rincian biaya di bawahnya) --}}
            <div class="px-6 pt-3 pb-2 space-y-3 border-b border-hairline dark:border-gray-700" x-data="{ expanded: false }">
                <div class="flex items-stretch gap-3">
                    <div class="flex-1 min-w-0">
                    <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                        wire:key="administrasi-rj-display-pasien-rj-header-{{ $rjNo ?? 'new' }}" />
                    </div>
                    {{-- Total Tagihan — clickable card untuk toggle rincian breakdown di ROW 2 --}}
                    <button type="button" x-on:click="expanded = !expanded"
                        :title="expanded ? 'Sembunyikan rincian biaya' : 'Tampilkan rincian biaya'"
                        class="group flex flex-col justify-center flex-shrink-0 px-8 pt-3 pb-2 min-w-[220px] text-right transition border rounded-2xl cursor-pointer bg-brand-green/10 dark:bg-brand-lime/10 border-brand-green/20 dark:border-brand-lime/20 hover:bg-brand-green/20 hover:border-brand-green/40 hover:shadow-md dark:hover:bg-brand-lime/20 dark:hover:border-brand-lime/40 focus:outline-none focus:ring-2 focus:ring-brand-green/40 dark:focus:ring-brand-lime/40">
                        <p
                            class="mb-1 text-xs font-medium tracking-wide uppercase text-brand-green dark:text-brand-lime whitespace-nowrap">
                            Total Tagihan
                        </p>
                        <p class="text-2xl font-bold text-ink dark:text-white tabular-nums whitespace-nowrap">
                            Rp {{ number_format($sumTotalRJ) }}
                        </p>
                        {{-- Footer: chevron + label "Lihat Rincian" (static), gray kontras + sedikit tebal --}}
                        <div
                            class="flex items-center justify-end gap-1 pt-1.5 mt-1.5 text-xs font-semibold border-t border-brand-green/20 dark:border-brand-lime/20 text-muted dark:text-gray-300 whitespace-nowrap">
                            <span>Lihat Rincian</span>
                            <svg class="w-3.5 h-3.5 transition-transform" :class="expanded ? 'rotate-180' : ''"
                                fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                            </svg>
                        </div>
                    </button>
                </div>

                {{-- ROW 2: Breakdown 10 item biaya — collapsible --}}
                <div x-show="expanded" x-collapse
                    class="p-2 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">
                    <div class="flex items-center gap-2">
                        <div class="grid grid-cols-10 gap-1.5 flex-1 min-w-0">
                        {{-- 3 Item Editable --}}
                        @foreach ([['label' => 'RS Admin', 'model' => 'editRsAdmin', 'value' => $editRsAdmin], ['label' => 'Admin OB', 'model' => 'editRjAdmin', 'value' => $editRjAdmin], ['label' => 'Uang Periksa', 'model' => 'editPoliPrice', 'value' => $editPoliPrice]] as $item)
                            <div
                                class="px-2.5 py-1.5 bg-canvas border border-brand-green/40 rounded-xl dark:bg-gray-900 dark:border-brand-lime/30">
                                <p class="text-xs text-muted dark:text-gray-400 mb-0.5 truncate">
                                    {{ $item['label'] }}</p>
                                <x-text-input type="text" x-data x-ref="input_{{ $loop->index }}"
                                    x-on:focus="$el.value = $el.value.replace('Rp ', '').replace(/\./g, '')"
                                    x-on:input="$el.value = $el.value.replace(/\D/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')"
                                    x-on:keydown.enter="$el.blur()"
                                    x-on:blur="
                                        let raw = parseInt($el.value.replace(/\./g, '')) || 0;
                                        $wire.set('{{ $item['model'] }}', raw).then(() => {
                                            $wire.saveAdminPrices();
                                            $el.value = 'Rp ' + new Intl.NumberFormat('id-ID').format(raw);
                                        })
                                    "
                                    value="Rp {{ number_format($item['value'], 0, ',', '.') }}" :disabled="$isFormLocked"
                                    class="w-full text-xs font-semibold tabular-nums" />
                            </div>
                        @endforeach

                        {{-- 7 Item Read Only --}}
                        @foreach ([['label' => 'Jasa Karyawan', 'value' => $sumJasaKaryawan], ['label' => 'Jasa Dokter', 'value' => $sumJasaDokter], ['label' => 'Jasa Medis', 'value' => $sumJasaMedis], ['label' => 'Obat', 'value' => $sumObat], ['label' => 'Laboratorium', 'value' => $sumLaboratorium], ['label' => 'Radiologi', 'value' => $sumRadiologi], ['label' => 'Tindakan Operasi', 'value' => $sumKamarOperasi], ['label' => 'Lain-Lain', 'value' => $sumLainLain]] as $item)
                            <div
                                class="px-2.5 py-1.5 bg-canvas border border-hairline rounded-xl dark:bg-gray-900 dark:border-gray-700">
                                <p class="text-xs text-muted dark:text-gray-400 mb-0.5 truncate">
                                    {{ $item['label'] }}</p>
                                <p class="text-xs font-semibold text-ink dark:text-gray-200 tabular-nums">
                                    Rp {{ number_format($item['value']) }}
                                </p>
                            </div>
                        @endforeach
                        </div>
                    </div>
                </div>
            </div>

            {{-- ═══════════ BODY ═══════════ --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    <div class="grid grid-cols-1 gap-3">

                        {{-- SUB-TAB --}}
                        <div x-data="{ tab: @entangle('activeTabAdministrasi') }"
                            x-on:administrasi-rj-goto-tab.window="
                                const tujuan = $event.detail;
                                // Lepas fokus dari field asal, kalau tidak penjaga anti-rebut
                                // di tab tujuan menganggap user sedang mengetik dan membatalkan diri.
                                document.activeElement?.blur();
                                tab = tujuan.tab;
                                if (tujuan.focus) setTimeout(() => window.dispatchEvent(new CustomEvent(tujuan.focus)), 120);
                            "
                            class="bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                            <x-tabs variant="underline" class="flex-wrap p-2">
                                @foreach ($EmrMenuAdministrasi as $menu)
                                    <x-tab active-expr="tab === '{{ $menu['ermMenuId'] }}'"
                                        x-on:click="tab = '{{ $menu['ermMenuId'] }}'">
                                        {{ $menu['ermMenuName'] }}
                                    </x-tab>
                                @endforeach
                            </x-tabs>

                            <div class="p-4 min-h-[300px]">

                                <div x-show="tab === 'JasaKaryawan'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.jasa-karyawan-rj :rjNo="$rjNo"
                                        wire:key="tab-jasa-karyawan-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'JasaDokter'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.jasa-dokter-rj :rjNo="$rjNo"
                                        wire:key="tab-jasa-dokter-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'JasaMedis'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.jasa-medis-rj :rjNo="$rjNo"
                                        wire:key="tab-jasa-medis-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'Obat'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.obat-rj :rjNo="$rjNo"
                                        wire:key="tab-obat-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'Laboratorium'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.laboratorium-rj :rjNo="$rjNo"
                                        wire:key="tab-laboratorium-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'Radiologi'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.radiologi-rj :rjNo="$rjNo"
                                        wire:key="tab-radiologi-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'KamarOperasi'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.kamar-operasi-rj :rjNo="$rjNo"
                                        wire:key="tab-kamar-operasi-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'LainLain'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.lain-lain-rj :rjNo="$rjNo"
                                        wire:key="tab-lain-lain-{{ $rjNo }}" />
                                </div>

                                <div x-show="tab === 'Kasir'" x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 translate-y-1"
                                    x-transition:enter-end="opacity-100 translate-y-0">
                                    <livewire:pages::transaksi.rj.administrasi-rj.kasir-rj :rjNo="$rjNo"
                                        wire:key="tab-kasir-{{ $rjNo }}" />
                                </div>

                            </div>
                        </div>
                    </div>

                    {{-- STATUS RESEP + SELESAI --}}
                    <div
                        class="flex items-end justify-between gap-4 p-4 bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                        <div class="grid flex-1 grid-cols-2 gap-4">
                            <div>
                                <x-input-label value="Status Pengambilan Obat" class="mb-2" />
                                <x-select-input wire:model.live="statusResep.status">
                                    <option value="">-- Pilih Status --</option>
                                    <option value="DITUNGGU">Ditunggu</option>
                                    <option value="DITINGGAL">Ditinggal</option>
                                </x-select-input>
                            </div>

                            <div>
                                <x-input-label for="keteranganResep" value="Keterangan Pasien" class="mb-1" />
                                <x-text-input id="keteranganResep"
                                    wire:model.live.debounce.800ms="statusResep.keterangan"
                                    placeholder="Masukkan catatan pasien…" class="w-full text-sm" />
                            </div>
                        </div>

                        <div class="flex-shrink-0">
                            @if (!empty($administrasiRj))
                                <div
                                    class="flex items-center gap-2 px-5 py-2.5 rounded-xl text-sm font-semibold
                                    text-success dark:text-success
                                    bg-emerald-50 dark:bg-emerald-900/20
                                    border border-emerald-200 dark:border-emerald-800">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <span>Selesai oleh
                                        <strong>{{ $administrasiRj['userLog'] }}</strong></span>
                                    <span class="text-xs font-normal text-emerald-500 dark:text-emerald-400">
                                        {{ $administrasiRj['userLogDate'] }}
                                    </span>
                                </div>
                            @else
                                <x-primary-button type="button"
                                    wire:click.prevent="setSelesaiAdministrasiStatus({{ $rjNo }})"
                                    wire:loading.attr="disabled" wire:target="setSelesaiAdministrasiStatus"
                                    class="gap-2">
                                    <span wire:loading.remove wire:target="setSelesaiAdministrasiStatus">
                                        <x-ikon nama="setujui" />
                                    </span>
                                    <span wire:loading wire:target="setSelesaiAdministrasiStatus">
                                        <x-loading class="w-4 h-4" />
                                    </span>
                                    Administrasi Selesai
                                </x-primary-button>
                            @endif
                        </div>
                    </div>

                </div>
            </div>

            {{-- ═══════════ FOOTER ═══════════ --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-2">

                    {{-- KIRI: Log Aktivitas — slate solid, manager ke atas (pola footer EMR/Administrasi RI) --}}
                    <div class="flex items-center gap-2">
                        @can('rj.emr.logAktivitas')
                            <x-primary-button type="button" wire:click="openLogAktivitas({{ $rjNo }})"
                                wire:loading.attr="disabled" wire:target="openLogAktivitas"
                                class="gap-1 !bg-slate-600 hover:!bg-slate-700 !text-white focus:!ring-slate-300 dark:!bg-slate-600 dark:!text-white dark:hover:!bg-slate-700 dark:focus:!ring-slate-900">
                                <span wire:loading.remove wire:target="openLogAktivitas" class="flex items-center gap-1">
                                    <x-ikon nama="riwayat" class="shrink-0" />
                                    Log Aktivitas
                                </span>
                                <span wire:loading wire:target="openLogAktivitas" class="flex items-center gap-1">
                                    <x-loading /> Memuat...
                                </span>
                            </x-primary-button>
                        @endcan
                    </div>

                    {{-- KANAN: Cetak + Tutup --}}
                    <div class="flex items-center gap-2">

                    {{-- PRB BPJS — daftar SRB ke VClaim & cetak; tidak menunggu posting kasir --}}
                    @if ($statusPRB && $klaimBpjs)
                        <x-info-button type="button" wire:click="openPRB" wire:loading.attr="disabled" wire:target="openPRB"
                            title="{{ $noSrb ? 'SRB ' . $noSrb . ' — lihat, ubah, atau cetak' : 'Daftarkan pasien PRB ke BPJS' }}">
                            <x-ikon nama="kirim" />
                            {{ $noSrb ? 'PRB BPJS: ' . $noSrb : 'PRB BPJS' }}
                        </x-info-button>
                    @endif

                    {{-- Tombol cetak hanya muncul saat transaksi selesai (bukan A/F) --}}
                    @if (!in_array($rjStatus, ['A', 'F']))
                        {{-- Cetak Kwitansi Obat (full) --}}
                        <x-cetak-button wire:click="cetakKwitansiObat" label="Cetak Kwitansi Obat" />

                        {{-- Cetak Kwitansi BPJS & Obat Kronis — hanya tampil saat kunjungan punya obat split kronis --}}
                        @if ($statusKronisHdr === 'Y')
                            {{-- Cetak Kwitansi BPJS (full dikurangi Obat Kronis) --}}
                            <x-cetak-button wire:click="cetakKwitansiBpjs" label="Cetak Kwitansi BPJS" />

                            {{-- Cetak Kwitansi Obat Kronis (qty kronis) --}}
                            <x-cetak-button wire:click="cetakKwitansiObatKronis" label="Cetak Obat Kronis" />
                        @endif

                        {{-- Cetak Resep Iter — resep asli ber-iter, atau kunjungan pengambilan ulangan --}}
                        @if ($statusIterHdr === 'Y' || $statusUlanganIter)
                            <x-cetak-button wire:click="cetakResepIter" label="Cetak Resep Iter" />
                        @endif

                        {{-- Salinan Resep PRB — dibawa pasien rujuk balik ke puskesmas/klinik --}}
                        @if ($statusPRB)
                            <x-cetak-button wire:click="cetakSalinanResepPRB" label="Cetak Salinan Resep PRB" />
                        @endif

                        {{-- Cetak Kwitansi --}}
                        <x-cetak-button wire:click="cetakKwitansi" label="Cetak Kwitansi" />
                    @endif

                    {{-- Tutup --}}
                    <x-secondary-button wire:click="closeModal" type="button"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    </div>

                </div>
            </div>

        </div>
        @endif
    </x-modal>

    {{-- Cetak components — daftar sekali di parent/modal --}}
    <livewire:pages::components.modul-dokumen.rj.kwitansi.cetak-kwitansi-rj wire:key="cetak-kwitansi-rj" />
    <livewire:pages::components.modul-dokumen.rj.kwitansi.cetak-kwitansi-rj-obat wire:key="cetak-kwitansi-rj-obat" />
    <livewire:pages::components.modul-dokumen.rj.resep-iter.cetak-resep-iter-rj wire:key="cetak-resep-iter-rj" />
    <livewire:pages::components.modul-dokumen.rj.salinan-resep-prb.cetak-salinan-resep-prb-rj wire:key="cetak-salinan-resep-prb-rj" />
    <livewire:pages::transaksi.rj.administrasi-rj.prb-rj-actions wire:key="prb-rj-actions" />
</div>

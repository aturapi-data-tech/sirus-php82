<?php
// resources/views/pages/transaksi/ugd/administrasi-ugd/transfer-ugd-ke-ri-actions.blade.php
//
// Komponen TERSENDIRI untuk memproses "Transfer ke RI" (rawat inap) dari kasir UGD.
// Dibuka via x-modal (pola sama seperti buka EMR UGD): tombol di kasir-ugd men-dispatch
// 'open-transfer-ugd-ke-ri' → komponen ini membuka modal 'transfer-ugd-ke-ri'.

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\PesanOkPending;
use App\Support\PesanLabPending;
use App\Support\NomorPelayanan;
use App\Support\Kamar\PemicuSinkronKamar;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Services\SatuSehat\BatalTransfer\BatalTransferUgdKeRi;

new class extends Component {
    // EmrRITrait dipakai HANYA untuk appendAdminLogRI — mencatat asal pasien di
    // perawatan RI yang baru dibuat. Diperiksa: nol nama method & properti yang
    // bertabrakan dengan EmrUGDTrait.
    use EmrUGDTrait, EmrRITrait, WithRenderVersioningTrait;

    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $rjNo = null;
    public ?string $regName = null;

    // ── Pilihan ruangan & bed ──
    public ?string $transferRoomId = null;
    public ?string $transferRoomName = null;
    public ?string $transferBedNo = null;
    public array $availableBeds = [];
    public bool $forceOccupiedBed = false;

    // ── Cara Masuk RI (master rsmst_entrytypes) ──
    public string $transferEntryId = '7'; // default MELALUI IGD
    public array $transferEntryOptions = [];

    // ── Admin Usia (par_id=3 "ADMIN USIA 14+") ──
    // Toggle manual seperti Daftar RI. Admin Status RI (par_id=2) TIDAK ikut toggle —
    // ia selalu dikenakan (lihat catatan di transferKeRI).
    public bool $statusAdminAge = false;
    public int $adminAge = 0;

    // ── Dokter Penerima RI ──
    // rstxn_rihdrs.dr_id = dokter PENERIMA, BUKAN DPJP — lihat ⚡daftar-ri yang
    // menampilkannya sebagai "Penerima:", sementara "DPJP:" diambil dari
    // pengkajianAwalPasienRawatInap.levelingDokter (diisi belakangan di EMR,
    // berlevel Utama/RawatGabung, bisa lebih dari satu dokter).
    //
    // Dulu dr_id RI disalin mentah dari dr_id UGD tanpa bisa dipilih. Sekarang bisa;
    // default tetap dokter UGD supaya perilaku lama tak berubah diam-diam kalau
    // petugas tak memilih apa-apa.
    public ?string $transferDrId = null;
    public ?string $transferDrName = null;

    // ── Jenis Klaim RI (wajib dipilih saat transfer; default = klaim UGD) ──
    public string $transferKlaimId = 'UM';
    public array $klaimOptions = [['klaimId' => 'UM', 'klaimDesc' => 'UMUM'], ['klaimId' => 'JM', 'klaimDesc' => 'BPJS'], ['klaimId' => 'JR', 'klaimDesc' => 'JASA RAHARJA'], ['klaimId' => 'JML', 'klaimDesc' => 'Asuransi Lain'], ['klaimId' => 'KR', 'klaimDesc' => 'Kronis']];

    // ── Rincian biaya UGD yang akan dipindahkan ke RI ──
    public array $biayaUGD = [];
    public int $transferRJ = 0;      // biaya RJ yg ditransfer ke UGD (rstxn_ugdtempadmins) — pos "Transfer"
    public int $totalBiayaUGD = 0;   // total lengkap = biaya UGD sendiri + Transfer (sama dgn sumTotalRJ kasir)

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-transfer-ugd-ke-ri'];

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    /* ===============================
     | OPEN — dipicu dari kasir UGD
     =============================== */
    #[On('open-transfer-ugd-ke-ri')]
    #[Authorize('pintu.open-transfer-ugd-ke-ri')]
    public function openTransfer(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;
        $this->resetTransferState();
        $this->resetValidation();

        // Guard: UGD masih aktif
        if ($this->checkUGDStatus($rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'UGD sudah diproses, tidak bisa ditransfer.');
            return;
        }

        // Guard: belum pernah ditransfer
        if ($pesan = $this->pesanSudahTransferRI($rjNo)) {
            $this->dispatch('toast', type: 'error', message: $pesan);
            return;
        }

        // Guard: kunjungan ber-operasi tidak boleh ditransfer (lihat daftarOkSudahTrfBiayaUGD).
        if ($nomorOkList = $this->daftarOkSudahTrfBiayaUGD($rjNo)) {
            $nomorOk = implode(', ', $nomorOkList);
            $this->dispatch('toast', type: 'error', message: "Kunjungan UGD ini memiliki transaksi Tindakan Operasi No. {$nomorOk}, transfer tidak bisa dilakukan. Selesaikan pembayaran di Kasir UGD, lalu daftarkan pasien langsung.");
            return;
        }

        // Nama pasien + klaim UGD (dipakai sbg default pilihan klaim RI)
        $hdr = DB::table('rstxn_ugdhdrs as h')
            ->leftJoin('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->where('h.rj_no', $rjNo)
            ->select('p.reg_name', 'h.klaim_id', 'h.dr_id', 'd.dr_name')
            ->first();
        if (!$hdr) {
            $this->dispatch('toast', type: 'error', message: 'Kunjungan UGD tidak ditemukan.');
            return;
        }
        $this->regName = $hdr->reg_name ?? null;
        $this->transferKlaimId = $hdr->klaim_id ?: 'UM';

        // Default DPJP = dokter UGD (perilaku lama), tapi kini bisa diganti lewat LOV.
        $this->transferDrId = $hdr->dr_id ?? null;
        $this->transferDrName = $hdr->dr_name ?? null;

        // Rincian biaya UGD (yang akan dipindahkan ke RI)
        $this->biayaUGD = $this->calculateUGDCosts($rjNo);

        // Pos "Transfer" = biaya RJ yang sebelumnya ditransfer ke UGD (rstxn_ugdtempadmins) —
        // ikut dipindahkan ke RI (cascade di transferKeRI). Konsisten dgn sumtrfRJ/sumTotalRJ kasir.
        $this->transferRJ = (int) DB::table('rstxn_ugdtempadmins')
            ->where('rj_no', $rjNo)
            ->selectRaw('nvl(sum(rj_admin + poli_price + acte_price + actp_price + actd_price + obat + lab + rad + other + rs_admin + nvl(ok,0)), 0) as total')
            ->value('total');

        $this->totalBiayaUGD = array_sum($this->biayaUGD) + $this->transferRJ;

        // Opsi Cara Masuk RI (master rsmst_entrytypes — sama dengan form Daftar RI)
        $this->transferEntryOptions = DB::table('rsmst_entrytypes')
            ->select('entry_id', 'entry_desc')
            ->orderBy('entry_id')
            ->get()
            ->map(fn($e) => ['entryId' => (string) $e->entry_id, 'entryDesc' => $e->entry_desc])
            ->toArray();

        $this->incrementVersion('modal-transfer-ugd-ke-ri');
        $this->dispatch('open-modal', name: 'transfer-ugd-ke-ri');
    }

    /**
     * Pesan guard "sudah pernah transfer" yang bisa DILACAK: menyebut RI tujuan
     * (No. RI, tgl masuk, ruang/bed, status) dari tautan rstxn_ribiayaselamadugds.
     * Null bila UGD ini belum punya tautan transfer — atau tautannya menunjuk RI
     * berstatus Batal ('F') dan baru saja dibersihkan otomatis.
     *
     * Kasus nyata (RI 63993, 2026-11-05): user sudah membatalkan inap, tapi tautan
     * masih tertinggal (Batal Inap dari kasir RI / Oracle 6i tidak menghapus tautan
     * ini; hanya "Batal Transfer" di kasir UGD yang menghapusnya).
     */
    private function pesanSudahTransferRI(int $rjNo): ?string
    {
        $link = DB::table('rstxn_ribiayaselamadugds')
            ->where('rj_no', $rjNo)
            ->select('ugd_no_rsri')
            ->first();

        if (!$link) {
            return null;
        }

        $ri = DB::table('rstxn_rihdrs as h')
            ->leftJoin('rsmst_rooms as r', 'r.room_id', '=', 'h.room_id')
            ->where('h.rihdr_no', $link->ugd_no_rsri)
            ->select('h.rihdr_no', 'h.ri_status', 'h.bed_no', 'r.room_name', DB::raw("to_char(h.entry_date, 'dd/mm/yyyy hh24:mi') as tgl_masuk"))
            ->first();

        if (!$ri) {
            return "Transfer ke RI sudah tercatat untuk UGD ini (No. RI {$link->ugd_no_rsri}), tetapi data RI tersebut tidak ditemukan. Hubungi Admin untuk membersihkan tautan transfer.";
        }

        if ($ri->ri_status === 'F') {
            $this->bersihkanTautanTransferRIBatal($rjNo, (int) $ri->rihdr_no);
            $this->dispatch('toast', type: 'warning', message: "Tautan transfer lama ke RI {$ri->rihdr_no} (status Batal) sudah dibersihkan. Transfer ke RI bisa dilanjutkan.");
            return null;
        }

        $statusDesc = ['I' => 'Dirawat', 'P' => 'Pulang', 'F' => 'Batal'][$ri->ri_status ?? ''] ?? ($ri->ri_status ?: '-');
        $lokasi = trim(($ri->room_name ?? '-') . ($ri->bed_no ? " bed {$ri->bed_no}" : ''));
        $pesan = "Transfer ke RI sudah pernah dilakukan untuk UGD ini: No. RI {$ri->rihdr_no}, masuk {$ri->tgl_masuk}, {$lokasi}, status {$statusDesc}.";

        return $pesan . match ($ri->ri_status) {
            'I' => ' Bila salah transfer, gunakan "Batal Transfer" di Kasir UGD.',
            default => ' Cek transaksi RI tersebut di Daftar RI.',
        };
    }

    /**
     * Bersihkan sisa transfer UGD→RI yang inap-nya sudah Batal — langkah yang sama
     * dengan "Batal Transfer" kasir UGD minus mengubah header (RI sudah 'F', UGD sudah 'A'):
     * biaya RJ yang ikut pindah dikembalikan ke rstxn_ugdtempadmins, lalu detail RI
     * (tempadmins, trfrooms) & tautan dihapus. Header RI tetap ada utk audit.
     */
    private function bersihkanTautanTransferRIBatal(int $rjNo, int $riHdrNo): void
    {
        $perluBatalSatuSehat = false;
        DB::transaction(function () use ($rjNo, $riHdrNo, &$perluBatalSatuSehat) {
            $this->lockUGDRow($rjNo);

            // Re-check di dalam lock: RI benar-benar Batal & tautan masih menunjuk ke sana.
            $statusRI = DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->value('ri_status');
            $masihTertaut = DB::table('rstxn_ribiayaselamadugds')
                ->where('rj_no', $rjNo)
                ->where('ugd_no_rsri', $riHdrNo)
                ->exists();
            if ($statusRI !== 'F' || !$masihTertaut) {
                return;
            }

            // Kembalikan biaya RJ yang ikut dipindah ke RI (kecuali flag 'UGD' = biaya UGD sendiri).
            $riTempList = DB::table('rstxn_ritempadmins')
                ->where('rihdr_no', $riHdrNo)
                ->where('tempadm_flag', '!=', 'UGD')
                ->get();

            $ugdTempNo = (int) DB::table('rstxn_ugdtempadmins')->max('tempadm_no') + 1;
            foreach ($riTempList as $row) {
                DB::table('rstxn_ugdtempadmins')->insert([
                    'tempadm_no'   => $ugdTempNo++,
                    'tempadm_date' => $row->tempadm_date,
                    'tempadm_flag' => $row->tempadm_flag,
                    'tempadm_ref'  => $row->tempadm_ref,
                    'rj_no'        => $rjNo,
                    'rj_admin'     => $row->rj_admin,
                    'poli_price'   => $row->poli_price,
                    'acte_price'   => $row->acte_price,
                    'actp_price'   => $row->actp_price,
                    'actd_price'   => $row->actd_price,
                    'obat'         => $row->obat,
                    'lab'          => $row->lab,
                    'rad'          => $row->rad,
                    'other'        => $row->other,
                    'rs_admin'     => $row->rs_admin,
                ]);
            }

            DB::table('rstxn_ritempadmins')->where('rihdr_no', $riHdrNo)->delete();
            DB::table('rsmst_trfrooms')->where('rihdr_no', $riHdrNo)->delete();
            DB::table('rstxn_ribiayaselamadugds')->where('rj_no', $rjNo)->delete();

            // SATUSEHAT: sama dengan Batal Transfer kasir — RI diberi Task 99, rujukan internal dicabut.
            $perluBatalSatuSehat = (new BatalTransferUgdKeRi())->tandai($rjNo, $riHdrNo);

            $this->appendAdminLogUGD($rjNo, 'Bersihkan tautan transfer ke RI #' . $riHdrNo . ' (RI berstatus Batal)');
        });

        if ($perluBatalSatuSehat && !BatalTransferUgdKeRi::jadwalkan($riHdrNo)) {
            $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tak terjangkau — batalkan Encounter RI #' . $riHdrNo . ' lewat kartu SATUSEHAT RI.', title: 'SATUSEHAT');
        }
    }

    /**
     * Nomor transaksi Kamar Operasi kunjungan UGD ini yang biayanya SUDAH
     * di-Trf Biaya (ok_status = 'L'). Kunjungan ber-operasi TIDAK boleh ditransfer
     * (keputusan user 2026-11-05): jasa operator & anestesi di RSVIEW_NEWDOCSALARIES
     * hanya terhitung bila UGD Lunas (rj_status='L') — setelah transfer statusnya 'I'
     * dan rihdr_no operasi NULL, sehingga jasanya tak masuk slip gaji mana pun.
     * Operasi Batal ('F') tidak menghalangi; yang 'A' sudah dijaga checkOkPendingUGD.
     */
    private function daftarOkSudahTrfBiayaUGD(int $rjNo): array
    {
        return DB::table('rstxn_oks')
            ->where('status_rjri', 'UGD')
            ->where('ref_no', $rjNo)
            ->where('ok_status', 'L')
            ->orderBy('ok_reg')
            ->pluck('ok_reg')
            ->map(fn($nomor) => (string) $nomor)
            ->all();
    }

    private function resetTransferState(): void
    {
        $this->transferRoomId = null;
        $this->transferRoomName = null;
        $this->transferBedNo = null;
        $this->availableBeds = [];
        $this->forceOccupiedBed = false;
        $this->transferEntryId = '7';
        // Wajib ikut di-reset: tanpa ini DPJP pasien sebelumnya terbawa ke pasien
        // berikutnya (komponen ini di-mount sekali per halaman, dipakai berulang).
        $this->transferDrId = null;
        $this->transferDrName = null;
        $this->statusAdminAge = false;
        $this->adminAge = 0;
    }

    /**
     * Tutup lewat server (dulu tombol X/Batal hanya Alpine): kosongkan rjNo supaya isi modal
     * (guard @if) benar-benar dihapus dan tidak di-mount ulang saat tutup.
     */
    public function closeModal(): void
    {
        $this->rjNo = null;
        $this->resetTransferState();
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'transfer-ugd-ke-ri');
    }

    /* ===============================
     | LOV ROOM
     =============================== */
    /** Toggle Admin Usia — pola sama dgn ⚡daftar-ri-actions: ON → par_id=3, OFF → 0. */
    public function updatedStatusAdminAge(): void
    {
        $this->adminAge = $this->statusAdminAge ? (int) (DB::table('rsmst_parameters')->where('par_id', 3)->value('par_value') ?? 0) : 0;
    }

    /** LOV DPJP RI — payload dari livewire/lov/dokter/lov-dokter. */
    #[On('lov.selected.dokter-transfer-ugd-ke-ri')]
    public function onDokterTransferRI(string $target, ?array $payload): void
    {
        $this->transferDrId = $payload['dr_id'] ?? null;
        $this->transferDrName = $payload['dr_name'] ?? null;
    }

    #[On('lov.cleared.dokter-transfer-ugd-ke-ri')]
    public function onDokterTransferRICleared(string $target): void
    {
        $this->transferDrId = null;
        $this->transferDrName = null;
    }

    #[On('lov.selected.room-transfer-ri')]
    public function onRoomTransferRI(string $target, ?array $payload): void
    {
        if ($payload) {
            $this->transferRoomId = $payload['room_id'] ?? null;
            $this->transferRoomName = $payload['room_name'] ?? null;
            $this->transferBedNo = $payload['bed_no'] ?? null;
            $this->loadBedsForRoom($this->transferRoomId);
        } else {
            $this->transferRoomId = null;
            $this->transferRoomName = null;
            $this->transferBedNo = null;
            $this->availableBeds = [];
        }
    }

    private function loadBedsForRoom(?string $roomId): void
    {
        if (!$roomId) {
            $this->availableBeds = [];
            return;
        }

        $rows = DB::table('rsmst_beds as b')
            ->leftJoin('rsmst_trfrooms as t', function ($j) {
                $j->on('t.room_id', '=', 'b.room_id')
                  ->on('t.bed_no', '=', 'b.bed_no')
                  ->whereNull('t.end_date');
            })
            ->select('b.bed_no', 'b.bed_desc', 't.rihdr_no as occupied_by')
            ->where('b.room_id', $roomId)
            ->orderBy('b.bed_no')
            ->get();

        $this->availableBeds = $rows->map(fn($r) => [
            'bed_no'      => $r->bed_no,
            'bed_desc'    => $r->bed_desc,
            'is_occupied' => !is_null($r->occupied_by),
            'occupied_by' => $r->occupied_by,
        ])->toArray();
    }

    public function selectTransferBed(string $bedNo): void
    {
        $this->transferBedNo = $bedNo;
    }

    public function isTransferBedOccupied(): bool
    {
        if (!$this->transferBedNo) {
            return false;
        }
        foreach ($this->availableBeds as $b) {
            if ($b['bed_no'] === $this->transferBedNo) {
                return $b['is_occupied'];
            }
        }
        return false;
    }

    public function getTransferBedOccupant(): ?int
    {
        if (!$this->transferBedNo) {
            return null;
        }
        foreach ($this->availableBeds as $b) {
            if ($b['bed_no'] === $this->transferBedNo && $b['is_occupied']) {
                return $b['occupied_by'] ?? null;
            }
        }
        return null;
    }

    /* ===============================
     | PROSES TRANSFER KE RI
     =============================== */
    public function transferKeRI(): void
    {
        if (!$this->rjNo) {
            $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
            return;
        }

        // Cek UGD masih aktif
        if ($this->checkUGDStatus($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'UGD sudah diproses, tidak bisa ditransfer.');
            return;
        }

        // Cek lab pending
        if ($this->checkLabPendingUGD($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: PesanLabPending::rangkai('UGD', $this->rjNo, 'Transfer UGD ke Rawat Inap tidak bisa dilakukan.'), opts: PesanLabPending::OPSI_TOAST);
            return;
        }

        // Guard: transaksi Kamar Operasi belum ditransfer. Transfer ke RI mengubah
        // rj_status jadi 'I', sedangkan Trf Biaya-UGD mensyaratkan 'A' — kalau lolos,
        // biaya operasinya tidak akan pernah bisa masuk tagihan mana pun.
        if ($this->checkOkPendingUGD($this->rjNo)) {
            $pesan = PesanOkPending::rangkai($this->daftarOkPendingUGD($this->rjNo), 'UGD', $this->rjNo, 'Transfer UGD ke Rawat Inap tidak bisa dilakukan.');
            $this->dispatch('toast', type: 'error', message: $pesan, opts: PesanOkPending::OPSI_TOAST);
            return;
        }

        // Guard: kunjungan ber-operasi tidak boleh ditransfer (lihat daftarOkSudahTrfBiayaUGD).
        if ($nomorOkList = $this->daftarOkSudahTrfBiayaUGD($this->rjNo)) {
            $nomorOk = implode(', ', $nomorOkList);
            $this->dispatch('toast', type: 'error', message: "Kunjungan UGD ini memiliki transaksi Tindakan Operasi No. {$nomorOk}, transfer tidak bisa dilakukan. Selesaikan pembayaran di Kasir UGD, lalu daftarkan pasien langsung.");
            return;
        }


        // Cek sudah pernah transfer
        if ($pesan = $this->pesanSudahTransferRI($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: $pesan);
            return;
        }

        // Cek room & bed dipilih
        if (empty($this->transferRoomId) || empty($this->transferBedNo)) {
            $this->dispatch('toast', type: 'error', message: 'Pilih ruangan dan bed terlebih dahulu.');
            return;
        }

        try {
            DB::transaction(function () {
                // Lock UGD row
                $this->lockUGDRow($this->rjNo);

                // Re-check
                if ($this->checkUGDStatus($this->rjNo)) {
                    throw new \RuntimeException('Data sudah diproses oleh user lain.');
                }

                $ugdHdr = DB::table('rstxn_ugdhdrs')->where('rj_no', $this->rjNo)->first();
                if (!$ugdHdr) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                // Cek lockstatus pasien
                $pasien = DB::table('rsmst_pasiens')
                    ->where('reg_no', $ugdHdr->reg_no)
                    ->lockForUpdate()
                    ->first();

                if ($pasien->lockstatus && !in_array($pasien->lockstatus, ['UGD', null])) {
                    throw new \RuntimeException("Pasien sedang dalam status {$pasien->lockstatus}, tidak bisa transfer.");
                }

                // Hitung biaya UGD
                $costs = $this->calculateUGDCosts($this->rjNo);
                $totalBiayaUGD = array_sum($costs);

                // Generate RI rihdr_no
                $riHdrNo = (int) DB::table('rstxn_rihdrs')->max('rihdr_no') + 1;
                $noBooking = NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RI);

                // Ambil shift saat ini
                $now = Carbon::now();
                $findShift = DB::table('rstxn_shiftctls')
                    ->select('shift')
                    ->whereNotNull('shift_start')->whereNotNull('shift_end')
                    ->whereRaw('? BETWEEN shift_start AND shift_end', [$now->format('H:i:s')])
                    ->first();

                // Insert RI header
                DB::table('rstxn_rihdrs')->insert([
                    'rihdr_no'    => $riHdrNo,
                    'reg_no'      => $ugdHdr->reg_no,
                    'nobooking'   => $noBooking,
                    'entry_date'  => DB::raw('SYSDATE'),
                    'entry_id'    => $this->transferEntryId ?: '7', // Cara Masuk RI (default MELALUI IGD)
                    // DPJP pilihan; fallback dokter UGD kalau LOV tak disentuh.
                    'dr_id'       => $this->transferDrId ?: $ugdHdr->dr_id,
                    'room_id'     => $this->transferRoomId,
                    'bed_no'      => $this->transferBedNo,
                    'klaim_id'    => $this->transferKlaimId ?: 'UM', // klaim dipilih di modal (default = klaim UGD)
                    'shift'       => (string) ($findShift?->shift ?? 1),
                    'ri_status'   => 'I',
                    'erm_status'  => 'A',
                    'ri_total'    => 0,
                    'ri_diskon'   => 0,
                    'ri_bayar'    => 0,
                    'ri_titip'    => 0,
                    // ⚠️  admin_status BUKAN flag — itu NOMINAL "Admin Status RI"
                    //     (rsmst_parameters par_id=2 = 50.000), dijumlahkan sebagai uang
                    //     di kasir-ri & PendapatanRsTrait. Dulu di-hardcode '0' di sini,
                    //     jadi tiap pasien masuk RI lewat IGD kehilangan admin RS 50.000
                    //     dari tagihan DAN laporan pendapatan. Selalu dikenakan, sama
                    //     seperti pendaftaran RI langsung (data: 50.000 di 35.643 record).
                    'admin_status' => (int) (DB::table('rsmst_parameters')->where('par_id', 2)->value('par_value') ?? 0),
                    // Yang bergantung usia hanya ini (par_id=3 "ADMIN USIA 14+"), lewat toggle.
                    'admin_age'   => $this->adminAge,
                    'police_case' => '0',
                    'trf_gudang_status' => '0',
                    'push_antrian_bpjs_status' => '0',
                ]);

                // Insert rsmst_trfrooms
                $room = DB::table('rsmst_rooms')
                    ->where('room_id', $this->transferRoomId)
                    ->select('room_price', 'perawatan_price', 'common_service')
                    ->first();

                $maxTrfr = (int) DB::table('rsmst_trfrooms')->max('trfr_no') + 1;

                DB::table('rsmst_trfrooms')->insert([
                    'trfr_no'         => $maxTrfr,
                    'rihdr_no'        => $riHdrNo,
                    'room_id'         => $this->transferRoomId,
                    'start_date'      => DB::raw('SYSDATE'),
                    'bed_no'          => $this->transferBedNo,
                    'room_price'      => $room->room_price ?? 0,
                    'perawatan_price' => $room->perawatan_price ?? 0,
                    'common_service'  => $room->common_service ?? 0,
                ]);

                // Insert biaya UGD sendiri ke rstxn_ritempadmins
                $tempadmNo = (int) DB::table('rstxn_ritempadmins')->max('tempadm_no') + 1;

                DB::table('rstxn_ritempadmins')->insert([
                    'tempadm_no'   => $tempadmNo,
                    'tempadm_date' => DB::raw('SYSDATE'),
                    'tempadm_flag' => 'UGD',
                    'tempadm_ref'  => $this->rjNo,
                    'rihdr_no'     => $riHdrNo,
                    'rj_admin'     => $costs['rjAdmin'],
                    'poli_price'   => $costs['poliPrice'],
                    'acte_price'   => $costs['actePrice'],
                    'actp_price'   => $costs['actpPrice'],
                    'actd_price'   => $costs['actdPrice'],
                    'obat'         => $costs['obat'],
                    'lab'          => $costs['lab'],
                    'rad'          => $costs['rad'],
                    'other'        => $costs['other'],
                    'ok'           => $costs['kamarOperasi'],
                    'rs_admin'     => $costs['rsAdmin'],
                ]);

                // Copy biaya RJ dari rstxn_ugdtempadmins ke rstxn_ritempadmins (cascade)
                $ugdTemps = DB::table('rstxn_ugdtempadmins')
                    ->where('rj_no', $this->rjNo)
                    ->get();

                foreach ($ugdTemps as $temp) {
                    $tempadmNo++;
                    DB::table('rstxn_ritempadmins')->insert([
                        'tempadm_no'   => $tempadmNo,
                        'tempadm_date' => $temp->tempadm_date,
                        'tempadm_flag' => $temp->tempadm_flag,
                        'tempadm_ref'  => $temp->tempadm_ref,
                        'rihdr_no'     => $riHdrNo,
                        'rj_admin'     => $temp->rj_admin,
                        'poli_price'   => $temp->poli_price,
                        'acte_price'   => $temp->acte_price,
                        'actp_price'   => $temp->actp_price,
                        'actd_price'   => $temp->actd_price,
                        'obat'         => $temp->obat,
                        'lab'          => $temp->lab,
                        'rad'          => $temp->rad,
                        'other'        => $temp->other,
                        'ok'           => $temp->ok,
                        'rs_admin'     => $temp->rs_admin,
                    ]);
                }

                // Hapus rstxn_ugdtempadmins (sudah di-copy ke RI)
                DB::table('rstxn_ugdtempadmins')->where('rj_no', $this->rjNo)->delete();

                // Insert link table
                DB::table('rstxn_ribiayaselamadugds')->insert([
                    'rj_no'              => $this->rjNo,
                    'ugd_no_rsri'        => $riHdrNo,
                    'tanggal_ugd'        => $ugdHdr->rj_date,
                    'total_biayaugd'     => $totalBiayaUGD,
                    'keterangan_biayaugd' => 'UNIT GAWAT DARURAT',
                ]);

                // Update UGD status → 'I'
                DB::table('rstxn_ugdhdrs')
                    ->where('rj_no', $this->rjNo)
                    ->update([
                        'rj_status'  => 'I',
                        'txn_status' => 'I',
                    ]);

                // Update lockstatus pasien → RI
                DB::table('rsmst_pasiens')
                    ->where('reg_no', $ugdHdr->reg_no)
                    ->update(['lockstatus' => 'RI']);

                $this->appendAdminLogUGD($this->rjNo, 'Transfer ke RI #' . $riHdrNo . ' (total biaya UGD Rp ' . number_format($totalBiayaUGD, 0, ',', '.') . ')');

                // findDataRI membaca rsview_rihdrs yang tidak memuat nobooking, jadi nomornya
                // wajib ditulis juga ke JSON. Tanpa ini, simpan pendaftaran RI berikutnya
                // menganggap nomor kosong lalu menggantinya dengan nomor baru.
                $dataDaftarRI = $this->findDataRI($riHdrNo);
                $dataDaftarRI['noBooking'] = $noBooking;
                $this->updateJsonRI($riHdrNo, $dataDaftarRI);

                // Sisi PENERIMA — lihat alasan yang sama di transfer-rj-ke-ugd-actions.
                // Baris RI baru saja di-insert tanpa datadaftarri_json; appendAdminLogRI
                // yang membentuk JSON awalnya. Membuka perawatan yang sudah ada di
                // Daftar RI selalu mode 'edit' yang menggabung per-field, jadi entri ini
                // tidak akan tertimpa simpan berikutnya.
                $this->appendAdminLogRI($riHdrNo, 'Pasien pindahan dari UGD #' . $this->rjNo . ' (total biaya UGD Rp ' . number_format($totalBiayaUGD, 0, ',', '.') . ')');

                // Node rujukanMasuk UGD SENGAJA tidak disalin ke RI (2026-12-20). Satu rujukan
                // resmi = satu Encounter: rujukan dari RS lain ditunjuk Encounter UGD, sedangkan
                // Encounter RI menunjuk rujukan internal UGD → RI (RujukanRawatInapTrait), yang
                // dibuat di Encounter UGD — jejak sampai RS lain tetap utuh lewat rantai itu.
                // Rujukan RS lain yang langsung meminta rawat inap didaftarkan lewat tombol
                // Rujukan Masuk di /ri/daftar, bukan lewat UGD.
            });

            // Bed kamar RI tujuan terisi → Aplicares/SIRS lewat antrean berjeda, tanpa toast.
            PemicuSinkronKamar::jadwalkan('', [(string) $this->transferRoomId]);

            // Tutup modal + refresh: kasir (lock), sibling admin, & list pelayanan
            $this->dispatch('close-modal', name: 'transfer-ugd-ke-ri');
            $this->dispatch('ugd-transferred-to-ri', rjNo: $this->rjNo);
            $this->dispatch('administrasi-ugd.updated');
            $this->dispatch('refresh-after-ugd.saved');   // list pelayanan UGD
            $this->dispatch('refresh-after-kasir.saved'); // list antrian kasir UGD
            $this->dispatch('toast', type: 'success', message: 'Transfer biaya UGD ke RI berhasil.');
            $this->rjNo = null; // isi modal (guard @if) ikut dihapus sesudah modal ditutup
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal transfer ke RI: ' . $e->getMessage());
        }
    }
};
?>

<div>
    <x-modal name="transfer-ugd-ke-ri" size="full" height="full" focusable>
        {{-- Isi modal hanya di-mount saat ada pasien: tertutup = nol komponen, buka = mount sekali,
             tutup = dihapus tanpa mount ulang (closeModal mengosongkan rjNo). --}}
        @if ($rjNo)
        <div class="flex flex-col h-full" wire:key="{{ $this->renderKey('modal-transfer-ugd-ke-ri', [$rjNo ?? 'new']) }}">

            {{-- ═══════════ HEADER ═══════════ --}}
            <x-modul-dokumen.header judul="Transfer ke Rawat Inap"
                ikon="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"
                jalur="UGD" />

            {{-- Display Pasien --}}
            @if ($rjNo)
                <div class="px-6 pt-3">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                        wire:key="transfer-ri-display-pasien-{{ $rjNo }}" />
                </div>
            @endif

            {{-- ═══════════ BODY (scroll) ═══════════ --}}
            <div class="flex-1 px-4 py-5 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="grid w-full grid-cols-1 gap-5 lg:grid-cols-5 lg:items-start">

                    {{-- ── TOTAL ADMINISTRASI (rincian biaya UGD yang dipindahkan) ── --}}
                    @php
                        // Label & urutan mengikuti rincian Administrasi/Kasir UGD (sumTotalRJ)
                        $biayaRows = [
                            'RS Admin'      => $biayaUGD['rsAdmin'] ?? 0,
                            'Admin OB'      => $biayaUGD['rjAdmin'] ?? 0,
                            'Uang Periksa'  => $biayaUGD['poliPrice'] ?? 0,
                            'Jasa Karyawan' => $biayaUGD['actePrice'] ?? 0,
                            'Jasa Dokter'   => $biayaUGD['actdPrice'] ?? 0,
                            'Jasa Medis'    => $biayaUGD['actpPrice'] ?? 0,
                            'Obat'          => $biayaUGD['obat'] ?? 0,
                            'Laboratorium'  => $biayaUGD['lab'] ?? 0,
                            'Radiologi'     => $biayaUGD['rad'] ?? 0,
                            'Lain-Lain'     => $biayaUGD['other'] ?? 0,
                            'Transfer'      => $transferRJ,
                        ];
                    @endphp
                    <div class="lg:col-span-3 overflow-hidden bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <div class="flex flex-wrap items-center gap-3 px-5 py-4 bg-gradient-to-r from-teal-600 to-teal-500 dark:from-teal-700 dark:to-teal-600">
                            <div>
                                <p class="text-xs font-medium tracking-wide uppercase text-white/80">Total Administrasi UGD</p>
                                <p class="text-2xl font-bold text-white">Rp {{ number_format($totalBiayaUGD) }}</p>
                            </div>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 text-xs font-semibold text-white rounded-full bg-white/20">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                                </svg>
                                Dipindahkan ke Rawat Inap
                            </span>
                        </div>
                        <div class="grid grid-cols-2 gap-px sm:grid-cols-3 lg:grid-cols-5 bg-hairline dark:bg-gray-700">
                            @foreach ($biayaRows as $label => $nominal)
                                <div class="px-3 py-2.5 bg-canvas dark:bg-gray-900">
                                    <p class="text-[11px] leading-tight text-muted dark:text-gray-400">{{ $label }}</p>
                                    <p class="text-sm font-semibold text-body dark:text-gray-200">Rp {{ number_format($nominal) }}</p>
                                </div>
                            @endforeach
                        </div>
                        <p class="px-5 py-2 text-[11px] text-muted-soft border-t border-hairline dark:border-gray-700">
                            Termasuk biaya Rawat Jalan bila pasien berasal dari transfer RJ. Seluruh biaya di atas akan menjadi tagihan Rawat Inap.
                        </p>
                    </div>

                    {{-- ── FORM RUANGAN & BED ── --}}
                    <div class="lg:col-span-2 p-5 space-y-4 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <h3 class="text-sm font-semibold text-ink dark:text-gray-200">Tujuan Rawat Inap</h3>

                        {{-- 1) Cara Masuk RI (atas sendiri) --}}
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-muted dark:text-gray-400">Cara Masuk</label>
                            <x-select-input wire:model="transferEntryId" class="w-full text-sm">
                                @foreach ($transferEntryOptions as $opt)
                                    <option value="{{ $opt['entryId'] }}">{{ $opt['entryDesc'] }}</option>
                                @endforeach
                            </x-select-input>
                        </div>

                        {{-- 2) Jenis Klaim RI (grid 3) --}}
                        <div>
                            <label class="mb-1 block text-xs font-semibold text-muted dark:text-gray-400">Jenis Klaim</label>
                            {{-- Kartu-tombol: seluruh body clickable via wire:click $set; state murni dari $transferKlaimId
                                 (solusi lokal — TIDAK mengubah komponen x-radio-button bersama) --}}
                            <div class="grid grid-cols-3 gap-2">
                                @foreach ($klaimOptions as $klaim)
                                    @php $selKlaim = $transferKlaimId === (string) $klaim['klaimId']; @endphp
                                    <button type="button"
                                        wire:click="$set('transferKlaimId', '{{ $klaim['klaimId'] }}')"
                                        class="flex items-center gap-2 p-3 text-left border rounded-lg transition
                                            {{ $selKlaim
                                                ? 'border-teal-500 bg-teal-50 dark:bg-teal-900/20 ring-1 ring-teal-500'
                                                : 'border-hairline bg-canvas hover:bg-surface-soft dark:border-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800' }}">
                                        <span class="flex items-center justify-center w-4 h-4 border-2 rounded-full shrink-0
                                            {{ $selKlaim ? 'border-teal-600' : 'border-gray-400 dark:border-gray-500' }}">
                                            @if ($selKlaim)
                                                <span class="w-2 h-2 rounded-full bg-teal-600"></span>
                                            @endif
                                        </span>
                                        <span class="text-sm {{ $selKlaim ? 'font-semibold text-teal-800 dark:text-teal-200' : 'text-body dark:text-gray-300' }}">
                                            {{ $klaim['klaimDesc'] }}
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        {{-- 3) Dokter Penerima — istilah mengikuti ⚡daftar-ri (baris "Penerima:").
                             BUKAN DPJP: DPJP diisi belakangan di EMR RI → Pengkajian Awal
                             (levelingDokter, berlevel Utama/RawatGabung & bisa lebih dari satu). --}}
                        <div class="w-full">
                            <label class="mb-1 block text-xs font-semibold text-muted dark:text-gray-400">Dokter
                                Penerima</label>
                            <livewire:lov.dokter.lov-dokter target="dokter-transfer-ugd-ke-ri"
                                :initialDrId="$transferDrId" label="Cari Dokter Penerima"
                                placeholder="Ketik nama/kode dokter..."
                                wire:key="lov-dokter-transfer-ugd-ke-ri-{{ $rjNo }}-{{ $renderVersions['modal-transfer-ugd-ke-ri'] ?? 0 }}" />
                            <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                Dokter yang menerima pasien di rawat inap. Default = dokter jaga UGD
                                @if ($transferDrName)
                                    (<span class="font-medium">{{ $transferDrName }}</span>)
                                @endif
                                . <span class="text-muted-soft">DPJP ditetapkan terpisah di EMR &rsaquo; Pengkajian
                                    Awal.</span>
                            </p>
                        </div>

                        {{-- 4) Admin RI — samakan dengan Daftar RI --}}
                        <div class="w-full">
                            <label class="mb-1 block text-xs font-semibold text-muted dark:text-gray-400">Admin Rawat
                                Inap</label>
                            @php
                                $adminStatusRI = (int) (\Illuminate\Support\Facades\DB::table('rsmst_parameters')->where('par_id', 2)->value('par_value') ?? 0);
                            @endphp
                            <div
                                class="px-3 py-2.5 space-y-2 border rounded-lg bg-surface-soft border-hairline dark:bg-gray-800/40 dark:border-gray-700">
                                <div class="flex flex-wrap items-center gap-x-2">
                                    <span class="text-xs text-muted dark:text-gray-400">Admin Status RI:</span>
                                    <span class="text-sm font-semibold text-teal-700 dark:text-teal-300">
                                        Rp {{ number_format($adminStatusRI) }}
                                    </span>
                                    <span class="text-xs text-muted-soft">(selalu dikenakan)</span>
                                </div>

                                {{-- :trueValue/:falseValue WAJIB utk properti bool (lihat catatan komponen) --}}
                                <x-toggle wire:model.live="statusAdminAge" :trueValue="true" :falseValue="false"
                                    label="Kenakan Biaya Admin Usia (14+)" />

                                @if ($statusAdminAge)
                                    <div class="flex items-center gap-2">
                                        <span class="text-xs text-muted">Nominal:</span>
                                        <span class="text-sm font-semibold text-blue-600 dark:text-blue-400">
                                            Rp {{ number_format($adminAge) }}
                                        </span>
                                    </div>
                                @endif
                            </div>
                        </div>

                        {{-- 5) Cari Ruangan (bawah sendiri) --}}
                        <div class="w-full">
                            <label class="mb-1 block text-xs font-semibold text-muted dark:text-gray-400">Ruangan</label>
                            <livewire:lov.room.lov-room target="room-transfer-ri"
                                wire:key="lov-room-transfer-ri-{{ $rjNo }}-{{ $renderVersions['modal-transfer-ugd-ke-ri'] ?? 0 }}" />
                        </div>

                        {{-- Pilih Bed --}}
                        @if ($transferRoomId && !empty($availableBeds))
                            <div>
                                <p class="mb-1.5 text-xs font-semibold text-muted dark:text-gray-400">Pilih Bed Tersedia</p>
                                <div class="flex flex-wrap items-center gap-2">
                                    @foreach ($availableBeds as $bed)
                                        @php
                                            $isOcc = $bed['is_occupied'];
                                            $isSel = $transferBedNo === $bed['bed_no'];
                                            $clickable = !$isOcc || $forceOccupiedBed;
                                        @endphp
                                        <button wire:key="bed-{{ $bed['bed_no'] }}" type="button"
                                            @if ($clickable) wire:click="selectTransferBed('{{ $bed['bed_no'] }}')" @endif
                                            @disabled(!$clickable)
                                            title="{{ $bed['bed_desc'] ?? '' }}{{ $isOcc ? ' — terpakai oleh RI #' . $bed['occupied_by'] : '' }}"
                                            class="px-3 py-1.5 rounded-lg text-xs font-mono font-semibold border transition
                                                {{ $isSel
                                                    ? ($isOcc
                                                        ? 'bg-amber-500 text-white border-amber-500 ring-2 ring-amber-300 dark:ring-amber-700'
                                                        : 'bg-blue-600 text-white border-blue-600 ring-2 ring-blue-300 dark:ring-blue-700')
                                                    : ($isOcc
                                                        ? ($forceOccupiedBed
                                                            ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 border-amber-300 dark:border-amber-700 hover:border-amber-500'
                                                            : 'bg-surface-soft dark:bg-gray-800 text-muted-soft dark:text-gray-600 border-hairline dark:border-gray-700 cursor-not-allowed line-through')
                                                        : 'bg-canvas dark:bg-gray-900 text-body dark:text-gray-300 border-gray-300 dark:border-gray-700 hover:border-blue-500 hover:text-blue-600') }}">
                                            Bed {{ $bed['bed_no'] }}
                                            @if ($isOcc)
                                                <span class="ml-1 text-[10px]">· RI #{{ $bed['occupied_by'] }}</span>
                                            @endif
                                        </button>
                                    @endforeach
                                    <x-toggle wire:model.live="forceOccupiedBed" :trueValue="true" :falseValue="false"
                                        label="Paksa pilih bed terpakai" class="ml-2" />
                                </div>
                                @if ($this->isTransferBedOccupied())
                                    <div class="mt-2 flex items-start gap-1.5 px-2.5 py-1.5 text-[11px] text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-300 dark:border-amber-700 rounded-lg">
                                        <svg class="w-3.5 h-3.5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <span>Bed dipilih masih ditempati RI #{{ $this->getTransferBedOccupant() }}. Pastikan koordinasi sebelum konfirmasi transfer.</span>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- ═══════════ FOOTER (sticky) ═══════════ --}}
            <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-4 border-t border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700">
                <div class="text-sm text-muted dark:text-gray-400">
                    @if ($transferRoomId && $transferBedNo)
                        Tujuan: <strong class="text-body dark:text-gray-200">{{ $transferRoomName }}</strong>
                        · Bed <strong class="text-body dark:text-gray-200">{{ $transferBedNo }}</strong>
                        · Total <strong class="text-teal-700 dark:text-teal-300">Rp {{ number_format($totalBiayaUGD) }}</strong>
                    @else
                        <span class="text-muted-soft">Pilih ruangan &amp; bed untuk melanjutkan.</span>
                    @endif
                </div>
                <div class="flex items-center gap-3">
                    <x-secondary-button type="button" wire:click="closeModal">
                        <x-ikon nama="batal" />
                        Batal
                    </x-secondary-button>
                    @if ($transferRoomId && $transferBedNo)
                        <x-confirm-button variant="warning" :action="'transferKeRI()'" title="Transfer ke RI"
                            message="Yakin ingin mentransfer biaya UGD (Rp {{ number_format($totalBiayaUGD) }}) ke Rawat Inap? Pasien akan masuk ruangan {{ $transferRoomName }} bed {{ $transferBedNo }}."
                            confirmText="Ya, transfer" cancelText="Batal">
                            <x-ikon nama="setujui" />
                            Konfirmasi Transfer ke RI
                        </x-confirm-button>
                    @endif
                </div>
            </div>
        </div>
        @endif
    </x-modal>
</div>

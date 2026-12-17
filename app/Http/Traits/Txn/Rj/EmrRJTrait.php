<?php

namespace App\Http\Traits\Txn\Rj;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Support\OracleLob;
use Throwable;

trait EmrRJTrait
{
    /**
     * Find EMR RJ data with cache-first logic.
     * - If datadaftarpolirj_json exists & valid: use it directly
     * - If null/invalid: fallback to database query (once)
     * - Validate rj_no: if not found or mismatched, return default
     *
     * ⚠️  Membaca dari VIEW (rsview_rjkasir) — tidak bisa di-lock.
     *     Untuk operasi read-modify-write, panggil lockRJRow() terlebih dahulu
     *     DI DALAM DB::transaction sebelum memanggil findDataRJ().
     *
     * Contoh penggunaan yang aman dari race condition:
     *
     *     DB::transaction(function () {
     *         $this->lockRJRow($this->rjNo);          // ← lock dulu
     *         $data = $this->findDataRJ($this->rjNo); // ← baru baca
     *         $data['pemeriksaan']['foo'] = 'bar';
     *         $this->updateJsonRJ($this->rjNo, $data);
     *     });
     */
    protected function findDataRJ($rjNo): array
    {
        $row = DB::table('rsview_rjkasir')
            ->select([
                'reg_no',
                'reg_name',
                'rj_no',
                'rj_status',
                'dr_id',
                'dr_name',
                'poli_id',
                'poli_desc',
                DB::raw("to_char(rj_date, 'dd/mm/yyyy hh24:mi:ss') as rj_date"),
                'shift',
                'klaim_id',
                'txn_status',
                'erm_status',
                'vno_sep',
                'no_antrian',
                'no_sep',
                'nobooking',
                'waktu_masuk_poli',
                'waktu_masuk_apt',
                'waktu_selesai_pelayanan',
                'kd_dr_bpjs',
                'kd_poli_bpjs',
                'datadaftarpolirj_json',
            ])
            ->where('rj_no', $rjNo)
            ->first();

        // Baca CLOB via helper anti-truncate/ORA-01555 (konsisten dgn RI/UGD/kasir).
        // Penting: kalau JSON terbaca terpotong/gagal → isValidRJJson false →
        // fallback ke template kosong (tanpa EMR/TTV) yg bisa menimpa data saat
        // read-modify-write. Helper ini meminimalkan risiko baca tak utuh.
        $json = $row
            ? OracleLob::read($row->datadaftarpolirj_json ?? null, 'rstxn_rjhdrs', 'rj_no', $rjNo, 'datadaftarpolirj_json')
            : '';

        if ($json !== '' && $this->isValidRJJson($json, $rjNo)) {
            $dataDaftarRJ = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $this->populateFromDatabaseEmrRJ($dataDaftarRJ, $row);
            return $dataDaftarRJ;
        }

        $builtData = $this->getDefaultRJTemplate();
        if ($row) {
            $this->populateFromDatabaseEmrRJ($builtData, $row);
        }

        return $builtData;
    }

    /**
     * Lock baris di tabel rstxn_rjhdrs (SELECT FOR UPDATE).
     *
     * Wajib dipanggil DI DALAM DB::transaction sebelum findDataRJ()
     * pada operasi yang melakukan read-modify-write ke datadaftarpolirj_json.
     * Mencegah race condition ketika dua user/request mengubah data bersamaan.
     *
     * @throws \RuntimeException jika row tidak ditemukan
     */
    protected function lockRJRow($rjNo): void
    {
        $exists = DB::table('rstxn_rjhdrs')
            ->where('rj_no', $rjNo)
            ->lockForUpdate()
            ->exists();

        if (! $exists) {
            throw new \RuntimeException("Data RJ #{$rjNo} tidak ditemukan untuk di-lock.");
        }
    }

    /**
     * Update JSON RJ dengan validasi rjNo.
     *
     * ⚠️  Tidak membungkus DB::transaction sendiri agar tidak membuat
     *     nested transaction di caller yang sudah punya transaksi.
     *     Selalu panggil method ini DI DALAM DB::transaction dari caller.
     *
     * @throws \RuntimeException jika rjNo tidak cocok
     * @throws \JsonException    jika payload gagal di-encode
     */
    public function updateJsonRJ(int $rjNo, array $payload): void
    {
        if (! isset($payload['rjNo']) || (int) $payload['rjNo'] !== $rjNo) {
            throw new \RuntimeException(
                "rjNo dalam payload ({$payload['rjNo']}) tidak sesuai dengan parameter ({$rjNo})."
            );
        }

        DB::table('rstxn_rjhdrs')
            ->where('rj_no', $rjNo)
            ->update([
                'datadaftarpolirj_json' => json_encode(
                    $payload,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                ),
            ]);

        \App\Support\PenandaTabModulDokumen::kabari($this, 'rj', 'rjNo', $rjNo);
    }

    /**
     * Append satu entry ke AdministrasiRJ.userLogs di JSON (audit terpadu admin + rekam medis).
     * Panggil DI DALAM DB::transaction setelah lockRJRow().
     *
     * @param string $category 'ADMIN' (transaksi/billing) | 'MR' (rekam medis/EMR).
     *                         Entri lama tanpa flag dianggap 'ADMIN' saat dibaca.
     */
    protected function appendAdminLogRJ(int $rjNo, string $keterangan, string $category = 'ADMIN'): void
    {
        $keterangan = \App\Support\LogText::sanitize($keterangan);

        $data = $this->findDataRJ($rjNo);

        $data['AdministrasiRJ']['userLogs'][] = [
            'userLog'     => auth()->user()->myuser_name ?? auth()->user()->name ?? 'SYSTEM',
            'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
            'userLogDesc' => $keterangan,
            'userLogCat'  => $category,
        ];

        $this->updateJsonRJ($rjNo, $data);
    }

    /**
     * Validate RJ JSON structure and rj_no match.
     */
    private function isValidRJJson(?string $json,  $expectedRjNo): bool
    {
        if (! $json || trim($json) === '') {
            return false;
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded)
                && isset($decoded['rjNo'])
                && $decoded['rjNo'] == $expectedRjNo;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Populate data dari view ke array dataDaftarRJ.
     */
    private function populateFromDatabaseEmrRJ(array &$dataDaftarRJ, object $row): void
    {
        $dataDaftarRJ['regNo']    = $row->reg_no   ?? '';
        $dataDaftarRJ['regName']  = $row->reg_name ?? '';

        $dataDaftarRJ['drId']    = $row->dr_id    ?? '';
        $dataDaftarRJ['drDesc']  = $row->dr_name  ?? '';
        $dataDaftarRJ['poliId']  = $row->poli_id  ?? '';
        $dataDaftarRJ['poliDesc'] = $row->poli_desc ?? '';

        $dataDaftarRJ['kddrbpjs']   = $row->kd_dr_bpjs  ?? '';
        $dataDaftarRJ['kdpolibpjs'] = $row->kd_poli_bpjs ?? '';

        $dataDaftarRJ['klaimId']     = $row->klaim_id ?? 'UM';
        $dataDaftarRJ['klaimStatus'] = $this->getKlaimStatus($row->klaim_id ?? 'UM');

        $dataDaftarRJ['rjNo']   = $row->rj_no  ?? null;
        $dataDaftarRJ['rjDate'] = $row->rj_date ?? '';
        $dataDaftarRJ['shift']  = $row->shift   ?? '';

        $dataDaftarRJ['rjStatus']  = $row->rj_status  ?? 'A';
        $dataDaftarRJ['txnStatus'] = $row->txn_status  ?? 'A';
        $dataDaftarRJ['ermStatus'] = $row->erm_status  ?? 'A';

        $dataDaftarRJ['noAntrian'] = $row->no_antrian ?? '';
        $dataDaftarRJ['noBooking'] = $row->nobooking  ?? '';

        $dataDaftarRJ['sep']['noSep'] = $row->vno_sep ?? $row->no_sep ?? '';

        $dataDaftarRJ['taskIdPelayanan']['taskId3'] =
            $row->rj_date ?? $dataDaftarRJ['taskIdPelayanan']['taskId3'] ?? '';
    }

    /**
     * Get klaim status dari klaim_id.
     */
    private function getKlaimStatus(string $klaimId): string
    {
        return DB::table('rsmst_klaimtypes')
            ->where('klaim_id', $klaimId)
            ->value('klaim_status') ?? 'UMUM';
    }

    /**
     * Get default RJ template.
     */
    private function getDefaultRJTemplate(): array
    {
        return [
            'regNo'    => '',
            'regName'  => '',
            'drId'     => '',
            'drDesc'   => '',
            'poliId'   => '',
            'poliDesc' => '',
            'klaimId'     => 'UM',
            'klaimStatus' => 'UMUM',
            'kunjunganId' => '1',

            'rjDate'    => '',
            'rjNo'      => '',
            'shift'     => '',
            'noAntrian' => '',
            'noBooking' => '',

            'slCodeFrom'             => '02',
            'passStatus'             => 'O',
            'rjStatus'               => 'A',
            'txnStatus'              => 'A',
            'ermStatus'              => 'A',
            'cekLab'                 => '0',
            'kunjunganInternalStatus' => '0',
            'noReferensi'            => '',
            'postInap'               => false,

            'internal12'      => '1',
            'internal12Desc'  => 'Faskes Tingkat 1',
            'internal12Options' => [
                ['internal12' => '1', 'internal12Desc' => 'Faskes Tingkat 1'],
                ['internal12' => '2', 'internal12Desc' => 'Faskes Tingkat 2 RS'],
            ],

            'kontrol12'      => '1',
            'kontrol12Desc'  => 'Faskes Tingkat 1',
            'kontrol12Options' => [
                ['kontrol12' => '1', 'kontrol12Desc' => 'Faskes Tingkat 1'],
                ['kontrol12' => '2', 'kontrol12Desc' => 'Faskes Tingkat 2 RS'],
            ],

            'taskIdPelayanan' => [
                'tambahPendaftaran' => '',
                'taskId1'           => '',
                'taskId1Status'  => '',
                'taskId2'           => '',
                'taskId2Status'  => '',
                'taskId3'           => '',
                'taskId3Status'  => '',
                'taskId4'           => '',
                'taskId4Status'  => '',
                'taskId5'           => '',
                'taskId5Status'  => '',
                'taskId6'           => '',
                'taskId6Status'  => '',
                'taskId7'           => '',
                'taskId7Status'  => '',
                'taskId99'          => '',
                'taskId99Status' => '',
            ],

            'sep' => [
                'noSep'  => '',
                'reqSep' => [],
                'resSep' => [],
            ],
        ];
    }

    /**
     * Cek apakah transaksi RJ masih aktif (rj_status = 'A').
     */
    protected function checkRJStatus($rjNo): bool
    {
        $row = DB::table('rstxn_rjhdrs')
            ->select('rj_status')
            ->where('rj_no', $rjNo)
            ->first();

        if (! $row || empty($row->rj_status)) {
            return false;
        }

        return $row->rj_status !== 'A';
    }

    /**
     * Cek apakah EMR RJ sudah dikunci (erm_status !== 'A').
     *
     * ✅ Fix: versi sebelumnya salah baca rj_status, seharusnya erm_status.
     */
    protected function checkEmrRJStatus($rjNo): bool
    {
        $row = DB::table('rstxn_rjhdrs')
            ->select('erm_status')
            ->where('rj_no', $rjNo)
            ->first();

        if (! $row || empty($row->erm_status)) {
            return false;
        }
        return false;
        // Dinyalakan kembali 2026-09-16: begitu dokter TTD-E (erm_status 'L'), EMR
        // RJ jadi baca-saja sampai ada yang membuka kuncinya. Aman karena tiap
        // stempel kini punya Buka Kunci sendiri, dan urutannya dipaksa dari yang
        // paling akhir menandatangani — membuka TTD dokter mengembalikan erm_status
        // ke 'A', yang membuat stempel perawat & screening bisa dibuka sesudahnya.
        return $row->erm_status !== 'A';
    }

    /**
     * Cek apakah ada lab pending (checkup_status='P') untuk transaksi ini.
     */
    protected function checkLabPendingRJ(int $rjNo): bool
    {
        return DB::table('lbtxn_checkuphdrs')
            ->where('status_rjri', 'RJ')
            ->where('checkup_status', 'P')
            ->where('ref_no', $rjNo)
            ->exists();
    }

    /**
     * Ada transaksi Kamar Operasi yang belum ditransfer (`ok_status = 'A'`)
     * untuk kunjungan ini?
     *
     * Konsepnya sama dengan checkLabPendingRJ: kunjungan yang pasiennya sedang
     * di kamar operasi belum boleh ditutup di kasir sebelum petugas OK menekan
     * Trf Biaya-RJ — kalau lolos, biayanya tidak akan pernah bisa masuk tagihan
     * karena transfer mensyaratkan `rj_status='A'`.
     *
     * `ok_status` NULL diperlakukan 'A' mengikuti NVL di form legacy rit006x.fmb.
     */
    protected function checkOkPendingRJ(int $rjNo): bool
    {
        return $this->queryOkPendingRJ($rjNo)->exists();
    }

    /** Nomor transaksi OK yang masih menggantung — untuk pesan ke petugas. */
    protected function daftarOkPendingRJ(int $rjNo): array
    {
        return $this->queryOkPendingRJ($rjNo)
            ->orderBy('ok_reg')
            ->pluck('ok_reg')
            ->map(fn($nomor) => (string) $nomor)
            ->all();
    }

    private function queryOkPendingRJ(int $rjNo)
    {
        return DB::table('rstxn_oks')
            ->where('status_rjri', 'RJ')
            ->where('ref_no', $rjNo)
            ->whereRaw("NVL(ok_status,'A') = 'A'");
    }

    /**
     * Hitung semua komponen biaya RJ — reusable di kasir & transfer.
     */
    protected function calculateRJCosts(int $rjNo): array
    {
        $hdr = DB::table('rstxn_rjhdrs')
            ->select('rs_admin', 'rj_admin', 'poli_price')
            ->where('rj_no', $rjNo)
            ->first();

        return [
            'rsAdmin'   => (int) ($hdr->rs_admin ?? 0),
            'rjAdmin'   => (int) ($hdr->rj_admin ?? 0),
            'poliPrice' => (int) ($hdr->poli_price ?? 0),
            'actePrice' => (int) DB::table('rstxn_rjactemps')->where('rj_no', $rjNo)->sum('acte_price'),
            'actdPrice' => (int) DB::table('rstxn_rjaccdocs')->where('rj_no', $rjNo)->sum('accdoc_price'),
            'actpPrice' => (int) DB::table('rstxn_rjactparams')->where('rj_no', $rjNo)->sum('pact_price'),
            'obat'      => (int) DB::table('rstxn_rjobats')->where('rj_no', $rjNo)
                ->selectRaw('nvl(sum(qty * price), 0) as total')->value('total'),
            'lab'       => (int) DB::table('rstxn_rjlabs')->where('rj_no', $rjNo)->sum('lab_price'),
            'rad'       => (int) DB::table('rstxn_rjrads')->where('rj_no', $rjNo)->sum('rad_price'),
            'other'     => (int) DB::table('rstxn_rjothers')->where('rj_no', $rjNo)->sum('other_price'),
            // Hasil "Trf Biaya" dari modul Penunjang -> Kamar Operasi. Tabel biaya
            // sendiri (bukan menumpang 'other') supaya di jurnal pendapatan operasi
            // tidak menyamar sebagai pendapatan lain-lain.
            'kamarOperasi' => (int) DB::table('rstxn_rjoks')->where('rj_no', $rjNo)->sum('ok_price'),
        ];
    }
}

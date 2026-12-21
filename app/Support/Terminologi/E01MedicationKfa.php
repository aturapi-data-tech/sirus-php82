<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → Medication.code (KFA, sys-ids.kemkes.go.id/kfa)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : e-resep non-racikan (EresepJson::lembar) · immst_products.product_id_satusehat
// │               → daftar obat ber-KFA + signa + waktu lembar
// │ Dipakai oleh: langkah medication-request RJ/UGD/RI (Kirim/*), langkah medication-dispense RI (Kirim/Ri),
// │               coding-anamnesa-rj|ugd|ri, RiwayatPengobatan, E03MedicationRequestItem
// │ Catatan     : JSON e-resep tak menyimpan KFA — selalu lookup master lewat productId
// └─────────────────────────────────────────────────────────────────────────

use App\Support\EresepJson;
use Illuminate\Support\Facades\DB;

/**
 * Obat NON-RACIKAN e-resep yang siap dikirim ke SATUSEHAT, sudah ber-kode KFA.
 *
 * JSON e-resep tidak menyimpan kode KFA sama sekali — yang ada `productId`. Kodenya
 * diambil dari master obat (`immst_products.product_id_satusehat`). Sebelum helper ini
 * ada, MedicationRequest & MedicationDispense masing-masing punya salinan logika ini,
 * dan salinan RJ/UGD sempat membaca key `kfaCode` yang tak pernah ada di JSON sehingga
 * 0 item terkirim sambil melapor "berhasil".
 *
 * Urutan keluarannya PENTING: dipakai membangun ulang pasangan resep→penyerahan untuk
 * kunjungan yang dikirim sebelum peta item dicatat (lihat E03MedicationRequestItem).
 *
 * Untuk racikan, lihat [[E02MedicationCompoundKfa]].
 */
class E01MedicationKfa
{
    /**
     * @param  int|null  $obatTanpaKfa  diisi jumlah item yang dilewati (productId kosong
     *                                  atau master belum punya KFA) — WAJIB dilaporkan
     *                                  pemanggil, jangan dibuang diam-diam.
     * @return array<int, array{code:string, display:string, productId:string, qty:int, takar:string, signa:string, resepDate:?string, taskIdPelayanan:array}>
     */
    public static function nonRacikanList(array $data, ?int &$obatTanpaKfa = null): array
    {
        $obatTanpaKfa = 0;
        $itemList = [];

        foreach (EresepJson::lembar($data) as $lembar) {
            foreach ($lembar['nonRacikan'] as $obat) {
                $productId = trim((string) ($obat['productId'] ?? ''));
                if ($productId === '') {
                    $obatTanpaKfa++;
                    continue;
                }
                $itemList[] = [
                    'productId' => $productId,
                    'productName' => (string) ($obat['productName'] ?? ''),
                    'qty' => (int) ($obat['qty'] ?? 1) ?: 1,
                    'signa' => self::signa($obat),
                    'resepDate' => $lembar['resepDate'],
                    'taskIdPelayanan' => $lembar['taskIdPelayanan'],
                ];
            }
        }

        if ($itemList === []) {
            return [];
        }

        $kfaMap = DB::table('immst_products')
            ->whereIn('product_id', array_values(array_unique(array_column($itemList, 'productId'))))
            ->get(['product_id', 'product_id_satusehat', 'product_name_satusehat', 'takar'])
            ->keyBy('product_id');

        $obatKfaList = [];
        foreach ($itemList as $obat) {
            $master = $kfaMap->get($obat['productId']);
            $kfaCode = trim((string) ($master->product_id_satusehat ?? ''));
            if ($kfaCode === '') {
                $obatTanpaKfa++;
                continue;
            }
            $obatKfaList[] = [
                'code' => $kfaCode,
                'display' => trim((string) ($master->product_name_satusehat ?? '')) ?: $obat['productName'],
                'productId' => $obat['productId'],
                'qty' => $obat['qty'],
                // Bentuk obat & satuan jumlah: E05MedicationFormTakar.
                'takar' => trim((string) ($master->takar ?? '')),
                'signa' => $obat['signa'],
                // RI: waktu per lembar resep (tulis/telaah/serah); RJ/UGD null/[] — pemanggil pakai waktu kunjungan
                'resepDate' => $obat['resepDate'],
                'taskIdPelayanan' => $obat['taskIdPelayanan'],
            ];
        }

        return $obatKfaList;
    }

    /**
     * Teks aturan pakai satu item e-resep — konvensi cetak repo (rakitSigna di cetak RM RI):
     * signaText bila ada, selain itu "signaX x signaHari"; catatan khusus ditempel. '' bila kosong.
     * Dikirim apa adanya sebagai dosageInstruction.text — arti angka TIDAK ditafsirkan ke timing.
     */
    public static function signa(array $obat): string
    {
        $signa = trim((string) ($obat['signaText'] ?? ''));
        if ($signa === '') {
            $signaX = trim((string) ($obat['signaX'] ?? ''));
            $signaHari = trim((string) ($obat['signaHari'] ?? ''));
            $signa = $signaX !== '' || $signaHari !== '' ? trim($signaX . ' x ' . $signaHari) : '';
        }
        $catatan = trim((string) ($obat['catatanKhusus'] ?? ''));

        return trim($signa . ($signa !== '' && $catatan !== '' ? ' — ' : '') . $catatan);
    }

    /**
     * KFA satu obat master (dipilih lewat LOV obat) — dipakai Riwayat Pengobatan & Alergi Obat
     * di layar Coding SATUSEHAT. null = master belum punya KFA (pemanggil wajib menolak).
     *
     * @return array{kfaCode: string, kfaDisplay: string}|null
     */
    public static function kfaProduk(string $productId): ?array
    {
        $master = DB::table('immst_products')->where('product_id', $productId)->first(['product_id_satusehat', 'product_name_satusehat']);
        $kode = trim((string) ($master->product_id_satusehat ?? ''));

        return $kode !== '' ? ['kfaCode' => $kode, 'kfaDisplay' => trim((string) ($master->product_name_satusehat ?? ''))] : null;
    }
}

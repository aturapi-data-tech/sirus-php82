<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationDispense.authorizingPrescription (→ MedicationRequest)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : satusehat.medicationRequestItems (dicatat saat resep dikirim)
// │               → pasangan obat ↔ id MedicationRequest untuk penyerahan
// │ Dipakai oleh: langkah medication-dispense RJ/UGD/RI (Kirim/*)
// │ Catatan     : bangunUlang() untuk kunjungan lama; jumlah tak cocok = ditolak
// └─────────────────────────────────────────────────────────────────────────

/**
 * Peta item MedicationRequest: pasangan "obat mana → MedicationRequest yang mana".
 *
 * Dicatat saat resep dikirim (`satusehat.medicationRequestItems`) supaya
 * MedicationDispense bisa menyebut `authorizingPrescription` yang benar tanpa menebak
 * lewat urutan daftar — geser satu item saja, obat tertaut ke resep yang salah.
 *
 * Untuk kunjungan yang resepnya dikirim SEBELUM peta ini ada, `bangunUlang()`
 * menyusunnya kembali: pengirimnya selalu memproses non-racikan dulu (urutan
 * E01MedicationKfa::nonRacikanList) baru grup racikan yang siap (urutan E02MedicationCompoundKfa::grupList),
 * jadi urutannya deterministik. Tetap DITOLAK bila jumlahnya tak cocok — lebih baik
 * minta dikirim ulang daripada memasangkan obat ke resep yang salah.
 */
class E03MedicationRequestItem
{
    /** @return array<int, array{id:string, jenis:string, kunci:string, kode:string, display:string, qty:int}> */
    public static function ambil(array $satuSehat, array $data): array
    {
        $itemList = $satuSehat['medicationRequestItems'] ?? [];
        if (!empty($itemList)) {
            return $itemList;
        }

        return self::bangunUlang($satuSehat['medicationRequestIds'] ?? [], $data);
    }

    /** [] bila tak bisa disusun ulang dengan yakin. */
    public static function bangunUlang(array $idList, array $data): array
    {
        if ($idList === []) {
            return [];
        }

        $urutan = [];
        foreach (E01MedicationKfa::nonRacikanList($data) as $obat) {
            $urutan[] = [
                'jenis' => 'nonRacikan',
                'kunci' => $obat['productId'],
                'kode' => $obat['code'],
                'display' => $obat['display'],
                'qty' => $obat['qty'],
            ];
        }
        foreach (E02MedicationCompoundKfa::grupList($data) as $grup) {
            if (!$grup['siap']) {
                continue;
            }
            $urutan[] = [
                'jenis' => 'racikan',
                'kunci' => $grup['noRacikan'],
                'kode' => '',
                'display' => $grup['display'],
                'qty' => $grup['qty'] ?? 1,
            ];
        }

        // Jumlah tak sama = daftar obat berubah sesudah resep dikirim → jangan tebak.
        if (count($urutan) !== count($idList)) {
            return [];
        }

        foreach ($urutan as $indeks => $item) {
            $urutan[$indeks] = ['id' => $idList[$indeks]] + $item;
        }

        return $urutan;
    }

    /**
     * RJ/UGD (satu lembar): jumlah racikan dibaca ulang dari e-resep. Resep yang dikirim sebelum 2026-12-21
     * mencatat qty racikan selalu 1. RI tidak memakai ini — nomor racikannya berulang antar-lembar.
     *
     * @param  array<int, array>  $itemList  satusehat.medicationRequestItems
     */
    public static function perbaruiQtyRacikan(array $itemList, array $data): array
    {
        $qtyPerNoRacikan = array_column(E02MedicationCompoundKfa::grupList($data), 'qty', 'noRacikan');
        foreach ($itemList as $indeks => $itemResep) {
            if (($itemResep['jenis'] ?? '') === 'racikan') {
                $itemList[$indeks]['qty'] = $qtyPerNoRacikan[$itemResep['kunci'] ?? ''] ?? 1;
            }
        }

        return $itemList;
    }

    /**
     * Isi `nomor` tiap item tersimpan = akhiran prescription-item `{noKunjungan}-{nomor}` yang dipakai saat
     * MedicationRequest-nya dikirim. Item yang sudah membawa `nomor` (dicatat sejak 2026-12-20) dibiarkan.
     *
     * Item lama tanpa `nomor` disusun ulang menurut cara penomoran lama (nomor = POSISI saat dikirim):
     *  - non-racikan = posisinya di daftar non-racikan e-resep sekarang (kemunculan ke-n productId yang sama);
     *    obat yang sudah dihapus dari e-resep → jumlah non-racikan tersimpan sampai item itu.
     *  - racikan = nomor non-racikan terbesar sebelum item itu + urutan racikan tersimpan.
     * Pada kiriman pertama yang lengkap hasilnya sama dengan urutan simpan (1, 2, 3, …); pada data yang sempat
     * bertabrakan (obat ditambahkan sesudah racikan terkirim) hasilnya ikut bertabrakan seperti yang dikirim dulu.
     *
     * @param  array<int, array>  $itemList  satusehat.medicationRequestItems, urutan simpan
     * @return array<int, array>  item yang sama, masing-masing dengan `nomor`
     */
    public static function lengkapiNomor(array $itemList, array $data): array
    {
        $posisiNonRacikanPerKunci = [];
        $jumlahKemunculanSekarang = [];
        foreach (array_values(E01MedicationKfa::nonRacikanList($data)) as $urutanObat => $obat) {
            $kemunculan = $jumlahKemunculanSekarang[$obat['productId']] = ($jumlahKemunculanSekarang[$obat['productId']] ?? 0) + 1;
            $posisiNonRacikanPerKunci["{$obat['productId']}#{$kemunculan}"] = $urutanObat + 1;
        }

        $jumlahNonRacikan = 0;
        $jumlahRacikan = 0;
        $nomorNonRacikanTerbesar = 0;
        $jumlahKemunculanTersimpan = [];
        foreach ($itemList as $indeks => $itemResep) {
            if (($itemResep['jenis'] ?? '') === 'racikan') {
                $jumlahRacikan++;
                $nomorDulu = max($nomorNonRacikanTerbesar, $jumlahNonRacikan) + $jumlahRacikan;
            } else {
                $jumlahNonRacikan++;
                $kunciObat = (string) ($itemResep['kunci'] ?? '');
                $kemunculan = $jumlahKemunculanTersimpan[$kunciObat] = ($jumlahKemunculanTersimpan[$kunciObat] ?? 0) + 1;
                $nomorDulu = $posisiNonRacikanPerKunci["{$kunciObat}#{$kemunculan}"] ?? $jumlahNonRacikan;
            }
            $nomorItem = (int) ($itemResep['nomor'] ?? 0) ?: $nomorDulu;
            if (($itemResep['jenis'] ?? '') !== 'racikan') {
                $nomorNonRacikanTerbesar = max($nomorNonRacikanTerbesar, $nomorItem);
            }
            $itemList[$indeks]['nomor'] = $nomorItem;
        }

        return $itemList;
    }

    /**
     * Nomor untuk item resep BARU: di atas semua nomor yang pernah terpakai (dan di atas jumlah item tersimpan,
     * jaga-jaga bila penomoran lama sempat bertabrakan) — nomor yang sudah dipakai tak pernah dibagikan lagi.
     *
     * @param  array<int, array>  $itemBernomorList  hasil lengkapiNomor()
     */
    public static function nomorBerikutnya(array $itemBernomorList): int
    {
        $nomorTerbesar = count($itemBernomorList);
        foreach ($itemBernomorList as $itemResep) {
            $nomorTerbesar = max($nomorTerbesar, (int) ($itemResep['nomor'] ?? 0));
        }

        return $nomorTerbesar + 1;
    }
}

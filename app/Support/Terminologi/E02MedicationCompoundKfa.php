<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → Medication.ingredient[] (KFA per bahan, racikan / compound)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : e-resep racikan (EresepJson) · immst_products.product_id_satusehat
// │               → grup racikan siap kirim + bahan yang menghalangi
// │ Dipakai oleh: langkah medication-request RJ/UGD/RI (Kirim/*), rj|Kirim/Ugd (langkah medication-dispense),
// │               MedicationRequestTrait, MedicationDispenseTrait, E03MedicationRequestItem
// └─────────────────────────────────────────────────────────────────────────

use App\Support\EresepJson;
use App\Support\Options\RacikanOptions;
use Illuminate\Support\Facades\DB;

/**
 * Menyiapkan grup racikan e-resep untuk dikirim ke SATUSEHAT sebagai compound.
 *
 * SATUSEHAT menuntut kode KFA PER BAHAN (Medication.ingredient[]), sedangkan JSON
 * e-resep tidak menyimpan kode KFA sama sekali — yang ada `productId` (kadang kosong)
 * dan `productName`. Kelas ini yang memetakannya, dari JSON saja:
 *
 *   1. `productId` terisi  → ambil product_id_satusehat dari immst_products.
 *   2. `productId` kosong  → cocokkan `productName` ke master obat, dan HANYA diterima
 *      bila ada TEPAT SATU produk ber-KFA dengan nama itu.
 *
 * Aturan (2): probe 2026-08-03 atas 200 kunjungan RJ menemukan 38 nama bahan tanpa
 * productId (393 baris) dan semuanya cocok persis satu di master — tapi begitu ada dua
 * produk bernama sama (beda kekuatan/merek), menebak berarti salah obat. Karena itu
 * kandidat ganda DITOLAK, bukan diambil yang pertama.
 *
 * Grup yang tidak lolos WAJIB dilaporkan pemanggil, jangan dibuang diam-diam
 * (lihat catatan App\Support\EresepJson).
 */
class E02MedicationCompoundKfa
{
    /**
     * Grup racikan siap-kirim beserta alasan untuk yang gagal.
     *
     * `qty` = jumlah racikan yang dibuat (null bila tak tertulis / tak bisa dipastikan); `signa` = aturan pakai.
     * `pembagianDosis` = "Dosis untuk" di e-resep ('' = racikan lama / belum dipilih); `dosis` = teks dosis dokter.
     *
     * @return array<int, array{noRacikan:string, display:string, jumlahBahan:int, qty:int|float|null, takar:string, signa:string, pembagianDosis:string,
     *                          siap:bool, alasan:string,
     *                          bahanList:array<int, array{code:string, display:string, dosis:string}>,
     *                          resepDate:?string, taskIdPelayanan:array}>
     */
    public static function grupList(array $data): array
    {
        $grupList = [];
        foreach (EresepJson::lembar($data) as $lembar) {
            foreach ($lembar['racikan'] as $noRacikan => $bahanList) {
                $grupList[] = ['noRacikan' => (string) $noRacikan, 'bahanList' => $bahanList,
                    'resepDate' => $lembar['resepDate'], 'taskIdPelayanan' => $lembar['taskIdPelayanan']];
            }
        }
        if ($grupList === []) {
            return [];
        }

        [$kfaByProductId, $kfaByNama] = self::petaKfa($grupList);

        $hasil = [];
        foreach ($grupList as $grup) {
            $bahanSiap = [];
            $gagal = [];

            foreach ($grup['bahanList'] as $bahan) {
                $productId = trim((string) ($bahan['productId'] ?? ''));
                $productName = trim((string) ($bahan['productName'] ?? ''));

                $master = $productId !== ''
                    ? ($kfaByProductId[$productId] ?? null)
                    : ($kfaByNama[mb_strtoupper($productName)] ?? null);

                if ($master === null) {
                    $gagal[] = $productName !== '' ? $productName : '(tanpa nama)';
                    continue;
                }

                $bahanSiap[] = ['code' => $master['code'], 'display' => $master['display'] ?: $productName, 'dosis' => trim((string) ($bahan['dosis'] ?? ''))];
            }

            $hasil[] = [
                'noRacikan' => $grup['noRacikan'],
                'display' => 'Racikan ' . $grup['noRacikan'] . ' (' . count($grup['bahanList']) . ' bahan)',
                'jumlahBahan' => count($grup['bahanList']),
                'qty' => self::qtyGrup($grup['bahanList']),
                'takar' => E05MedicationFormTakar::takarRacikan($grup['bahanList']),
                'signa' => self::signaGrup($grup['bahanList']),
                'pembagianDosis' => (string) RacikanOptions::pembagianRacikan($grup['bahanList'], (string) ($grup['bahanList'][0]['noRacikan'] ?? '')),
                'siap' => $gagal === [] && $bahanSiap !== [],
                'alasan' => $gagal === [] ? '' : 'bahan tanpa padanan KFA: ' . implode(', ', $gagal),
                'bahanList' => $bahanSiap,
                'resepDate' => $grup['resepDate'],
                'taskIdPelayanan' => $grup['taskIdPelayanan'],
            ];
        }

        return $hasil;
    }

    /**
     * Jumlah racikan satu grup. Dokter menulisnya di SATU baris bahan saja (baris lain kosong), jadi dibaca dari
     * seluruh grup. Kosong, bukan angka, atau berbeda antar-baris → null: tidak ditebak.
     */
    private static function qtyGrup(array $bahanList): int|float|null
    {
        $qtyList = [];
        foreach ($bahanList as $bahan) {
            $qtyTeks = trim((string) ($bahan['qty'] ?? ''));
            if ($qtyTeks === '') {
                continue;
            }
            if (!is_numeric($qtyTeks) || $qtyTeks <= 0) {
                return null;
            }
            $qtyList[] = $qtyTeks + 0;
        }
        $qtyUnikList = array_values(array_unique($qtyList));

        return count($qtyUnikList) === 1 ? $qtyUnikList[0] : null;
    }

    /**
     * Aturan pakai satu grup = kolom Signa racikan (`catatanKhusus`), biasanya ditulis di satu baris bahan.
     * signaX / signaHari SENGAJA tidak dibaca: form racikan tak menampilkannya, isinya selalu bawaan 1 x 1.
     */
    private static function signaGrup(array $bahanList): string
    {
        $signaList = array_map(fn($bahan) => trim((string) ($bahan['catatanKhusus'] ?? '')), $bahanList);

        // Isian "s" / "S." saja = awalan signa yang belum diisi (kebiasaan UGD di baris awal), bukan aturan pakai.
        return implode('; ', array_unique(array_filter($signaList, fn($signa) => !in_array(strtolower($signa), ['', 's', 's.'], true))));
    }

    /**
     * Baris pratinjau kartu Resep: satu baris per grup racikan, termasuk yang TIDAK dikirim beserta sebabnya.
     *
     * @return list<array{label: string, nilai: string, ket: string}>
     */
    public static function pratinjauList(array $data): array
    {
        $pratinjauRacikanList = [];
        foreach (self::grupList($data) as $grupRacikan) {
            $pratinjauRacikanList[] = $grupRacikan['siap']
                ? [
                    'label' => 'Racikan ' . $grupRacikan['noRacikan'],
                    'nilai' => implode(', ', array_map(fn($bahan) => $bahan['display'] . ($bahan['dosis'] !== '' ? " [{$bahan['dosis']}]" : '')
                        . (self::strength($bahan, $grupRacikan) === [] ? ' (dosis tidak dikirim)' : ''), $grupRacikan['bahanList'])),
                    'ket' => ($grupRacikan['qty'] !== null ? 'qty ' . $grupRacikan['qty'] : 'jumlah tidak tertulis, dikirim 1')
                        . ' · ' . ($grupRacikan['signa'] !== '' ? $grupRacikan['signa'] : 'tanpa signa'),
                ]
                : ['label' => 'TIDAK dikirim', 'nilai' => $grupRacikan['display'], 'ket' => $grupRacikan['alasan']];
        }

        return $pratinjauRacikanList;
    }

    /** Ringkasan untuk kartu: berapa grup siap kirim, berapa yang tidak. */
    public static function ringkas(array $data): array
    {
        $grupList = self::grupList($data);
        $siap = array_values(array_filter($grupList, fn($grup) => $grup['siap']));

        return [
            'total' => count($grupList),
            'siap' => count($siap),
            'takSiap' => count($grupList) - count($siap),
        ];
    }

    /**
     * Dua peta lookup master obat, diambil sekali untuk semua bahan:
     * productId → KFA, dan NAMA (huruf besar) → KFA bila namanya tak kembar.
     */
    private static function petaKfa(array $grupList): array
    {
        $productIdList = [];
        $namaList = [];
        foreach ($grupList as $grup) {
            foreach ($grup['bahanList'] as $bahan) {
                $productId = trim((string) ($bahan['productId'] ?? ''));
                if ($productId !== '') {
                    $productIdList[$productId] = true;
                    continue;
                }
                $nama = trim((string) ($bahan['productName'] ?? ''));
                if ($nama !== '') {
                    $namaList[mb_strtoupper($nama)] = true;
                }
            }
        }

        $kfaByProductId = [];
        if ($productIdList !== []) {
            $kfaByProductId = DB::table('immst_products')
                ->whereIn('product_id', array_keys($productIdList))
                ->whereRaw("product_id_satusehat IS NOT NULL AND LENGTH(TRIM(product_id_satusehat)) > 0")
                ->get(['product_id', 'product_id_satusehat', 'product_name_satusehat', 'product_name'])
                ->mapWithKeys(fn($baris) => [(string) $baris->product_id => [
                    'code' => trim((string) $baris->product_id_satusehat),
                    'display' => trim((string) ($baris->product_name_satusehat ?: $baris->product_name)),
                ]])
                ->all();
        }

        $kfaByNama = [];
        if ($namaList !== []) {
            $kandidat = DB::table('immst_products')
                ->whereIn(DB::raw('UPPER(TRIM(product_name))'), array_keys($namaList))
                ->whereRaw("product_id_satusehat IS NOT NULL AND LENGTH(TRIM(product_id_satusehat)) > 0")
                ->get(['product_id_satusehat', 'product_name_satusehat', 'product_name']);

            $perNama = [];
            foreach ($kandidat as $baris) {
                $perNama[mb_strtoupper(trim((string) $baris->product_name))][] = [
                    'code' => trim((string) $baris->product_id_satusehat),
                    'display' => trim((string) ($baris->product_name_satusehat ?: $baris->product_name)),
                ];
            }
            foreach ($perNama as $nama => $daftar) {
                // Nama kembar = ambigu → tidak dipakai, bahan itu dilaporkan gagal.
                if (count($daftar) === 1) {
                    $kfaByNama[$nama] = $daftar[0];
                }
            }
        }

        return [$kfaByProductId, $kfaByNama];
    }

    /**
     * Bentuk FHIR Medication.ingredient[] untuk satu grup (hasil grupList).
     *
     * @param  bool  $diserahkan  true = MedicationDispense (obat asal yang terpakai untuk seluruh racikan)
     */
    public static function fhirIngredient(array $grupRacikan, bool $diserahkan = false): array
    {
        return array_map(fn($bahan) => [
            'itemCodeableConcept' => [
                'coding' => [[
                    'system' => 'http://sys-ids.kemkes.go.id/kfa',
                    'code' => $bahan['code'],
                    'display' => $bahan['display'],
                ]],
            ],
            'isActive' => true,
        ] + array_filter(['strength' => self::strength($bahan, $grupRacikan, $diserahkan)]), $grupRacikan['bahanList']);
    }

    /**
     * Jenis racikan: "Semua, dibagi rata" = EP (non-d.t.d), selain itu SD (d.t.d; racikan lama selalu dikirim SD).
     *
     * @return array{medicationTypeCode: string, medicationTypeDisplay: string}
     */
    public static function jenis(array $grupRacikan): array
    {
        return ($grupRacikan['pembagianDosis'] ?? '') === 'dibagiRata'
            ? ['medicationTypeCode' => 'EP', 'medicationTypeDisplay' => 'Divide into equal parts']
            : ['medicationTypeCode' => 'SD', 'medicationTypeDisplay' => 'Give of such doses'];
    }

    /** MedicationRequest.dispenseRequest: jumlah racikan jadi yang diminta. [] bila jumlahnya tak tertulis. */
    public static function dispenseRequest(array $grupRacikan): array
    {
        return $grupRacikan['qty'] === null ? [] : ['quantity' => E05MedicationFormTakar::jumlah($grupRacikan['qty'], $grupRacikan['takar'])];
    }

    /**
     * Medication.ingredient[].strength (Playbook Kefarmasian 1.4), dari dosis yang ditulis dokter:
     *   tiap kapsul / bungkus : 5 mg per 1 kapsul; penyerahan bersatuan tablet = 1/2 x 60 → 30 tablet per 60 kapsul
     *   semua, dibagi rata    : 10 tablet per 30 kapsul
     *
     * [] (tidak dikirim, tidak ditebak) bila "Dosis untuk" belum dipilih, dosis tak terbaca ("sesuai bb"),
     * bentuk racikan tak diketahui, atau dibagi rata tanpa jumlah.
     */
    private static function strength(array $bahan, array $grupRacikan, bool $diserahkan = false): array
    {
        $hasilUrai = RacikanOptions::uraiDosis($bahan['dosis'] ?? '');
        $nilaiDosis = self::angkaDosis($hasilUrai['nilai']);
        $dibagiRata = ($grupRacikan['pembagianDosis'] ?? '') === 'dibagiRata';
        $jumlahRacikan = $grupRacikan['qty'];

        if (($grupRacikan['pembagianDosis'] ?? '') === '' || $nilaiDosis === null || $hasilUrai['satuan'] === ''
            || $grupRacikan['takar'] === '' || ($dibagiRata && $jumlahRacikan === null)) {
            return [];
        }

        $pembagi = $dibagiRata ? $jumlahRacikan : 1;
        $satuanTakar = ['tablet' => 'Tablet', 'kapsul' => 'Kapsul'][$hasilUrai['satuan']] ?? null;
        if ($diserahkan && !$dibagiRata && $satuanTakar !== null && $jumlahRacikan !== null) {
            $nilaiDosis *= $jumlahRacikan;
            $pembagi = $jumlahRacikan;
        }
        $nilaiDosis = round($nilaiDosis, 4);
        $kodeUcum = $hasilUrai['satuan'] === 'ml' ? 'mL' : $hasilUrai['satuan'];

        return [
            'numerator' => $satuanTakar !== null
                ? E05MedicationFormTakar::jumlah($nilaiDosis, $satuanTakar)
                : ['value' => $nilaiDosis, 'unit' => $kodeUcum, 'system' => 'http://unitsofmeasure.org', 'code' => $kodeUcum],
            'denominator' => E05MedicationFormTakar::jumlah($pembagi, $grupRacikan['takar']),
        ];
    }

    /** "5" / "0,5" / "1/2" → angka; null bila bukan angka. */
    private static function angkaDosis(string $nilai): ?float
    {
        if (preg_match('/^(\d+(?:[.,]\d+)?)(?:\/(\d+))?$/', $nilai, $cocok) !== 1) {
            return null;
        }
        $angka = (float) str_replace(',', '.', $cocok[1]);
        $penyebut = (int) ($cocok[2] ?? 1);

        return $angka > 0 && $penyebut > 0 ? $angka / $penyebut : null;
    }
}

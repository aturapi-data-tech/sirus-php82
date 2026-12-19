<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationRequest (KFA; racikan = compound)
// │ Jalur       : RJ
// │ Arah data   : eresep (non-racikan) + eresepRacikan, kode KFA dari immst_products
// │               (E01MedicationKfa · E02MedicationCompoundKfa)
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter peresep)
// │ Urutan kirim: sesudah procedure; WAJIB sebelum medication-dispense & telaah-resep
// │ Simpan key  : satusehat.medicationRequestIds · medicationRequestItems (peta item untuk Dispense)
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ), Kirim Semua
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\E01MedicationKfa;
use App\Support\Terminologi\E02MedicationCompoundKfa;

/**
 * Resep obat RJ. Non-racikan = satu MedicationRequest per obat ber-KFA; racikan = compound bila SEMUA
 * bahannya ber-KFA. Yang tak terkirim (tanpa KFA / racikan tak lengkap) WAJIB disebut di pesan hasil.
 * Sekali terkirim (medicationRequestIds terisi) tidak dikirim ulang.
 */
class MedicationRequestRj extends LangkahKirim
{
    use MedicationRequestTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'medication-request';
    }

    public function judul(): string
    {
        return 'Medication Request';
    }

    public function keterangan(): string
    {
        return 'Resep obat (KFA).';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['medicationRequestIds', 'medicationRequestItems', 'medicationRequestIdPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdMedicationRequestPerItem = (array) $konteks->satuSehat('medicationRequestIdPerItem', []);
        $itemTersimpanList = array_values((array) $konteks->satuSehat('medicationRequestItems', []));
        if ($petaIdMedicationRequestPerItem === [] && !empty($konteks->satuSehat('medicationRequestIds'))) {
            // Dikirim sebelum peta per item ada: tak bisa dipastikan item mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Resep obat sudah pernah dikirim.');
        }

        $dataKunjunganRj = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj);
        $tanggalResep = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $obatTanpaKfa = 0;
        $obatList = E01MedicationKfa::nonRacikanList($dataKunjunganRj, $obatTanpaKfa);
        $racikanList = E02MedicationCompoundKfa::grupList($dataKunjunganRj);
        $itemPerKunci = $this->itemResepPerKunci($konteks->noKunjungan, $obatList, $racikanList);
        $racikanGagalList = [];
        foreach ($racikanList as $grupRacikan) {
            if (!$grupRacikan['siap']) {
                $racikanGagalList[] = "{$grupRacikan['noRacikan']} ({$grupRacikan['alasan']})";
            }
        }
        if ($itemPerKunci === []) {
            throw new \DomainException('Tidak ada obat yang bisa dikirim: belum ada padanan kode KFA di Master Obat.');
        }

        // Bagian payload yang sama untuk non-racikan & racikan.
        $payloadBersama = [
            'orgId' => config('satusehat.organization_id'), 'prescriptionId' => $konteks->noKunjungan,
            'patientId' => $ihsPasien, 'patientName' => (string) ($dataKunjunganRj['regName'] ?? ''),
            'encounterId' => $encounterId, 'requesterId' => $ihsDokter, 'requesterName' => (string) ($dataKunjunganRj['drDesc'] ?? ''),
            'authoredOn' => $tanggalResep, 'category' => 'outpatient',
            // Playbook RJ 16b: resep aktif (default trait 'completed' keliru untuk resep baru).
            'status' => 'active',
            'medicationFormCode' => 'BS066', 'medicationFormDisplay' => 'Tablet',
        ];

        $hasilPerItem = $this->kirimPerItem($petaIdMedicationRequestPerItem, $itemPerKunci,
            function (array $itemResep, string $kunciItem) use ($payloadBersama, &$itemTersimpanList): string {
                $responsMedicationRequest = $this->createMedicationRequest($payloadBersama + $itemResep['payload']);
                $idSatuSehat = (string) ($responsMedicationRequest['id'] ?? '');
                if ($idSatuSehat !== '') {
                    // Peta eksplisit untuk MedicationDispense: tanpa ini dispense harus menebak pasangan
                    // resepnya lewat urutan daftar.
                    $itemTersimpanList[] = ['id' => $idSatuSehat] + $itemResep['ringkas'];
                }

                return $idSatuSehat;
            },
            function (array $petaIdMedicationRequestPerItem) use ($konteks, &$itemTersimpanList): void {
                $konteks->simpan([
                    'medicationRequestIdPerItem' => $petaIdMedicationRequestPerItem,
                    'medicationRequestIds' => array_values($petaIdMedicationRequestPerItem),
                    'medicationRequestItems' => $itemTersimpanList,
                ]);
            });

        // Yang tak terkirim WAJIB dilaporkan — lihat catatan App\Support\EresepJson.
        $catatanList = [];
        if ($racikanGagalList !== []) {
            $catatanList[] = count($racikanGagalList) . ' racikan tidak dikirim — ' . implode('; ', $racikanGagalList) . '.';
        }
        if ($obatTanpaKfa > 0) {
            $catatanList[] = "{$obatTanpaKfa} obat dilewati karena belum ada kode KFA di Master Obat.";
        }
        if ($hasilPerItem['tanpaIdList'] !== []) {
            $catatanList[] = count($hasilPerItem['tanpaIdList']) . ' obat dijawab SATUSEHAT tanpa id — dicoba lagi pada kiriman berikutnya.';
        }
        $catatanHasilKirim = $catatanList === [] ? '' : ' ' . implode(' ', $catatanList);

        if ($hasilPerItem['jumlahBaru'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id MedicationRequest.' . $catatanHasilKirim);
            }

            return HasilKirim::sudahTerkirim('Semua obat di resep sudah terkirim.' . $catatanHasilKirim);
        }

        return HasilKirim::sukses('Resep obat berhasil dikirim (' . $hasilPerItem['jumlahBaru'] . ' item baru, '
            . count($hasilPerItem['petaId']) . ' total).' . $catatanHasilKirim);
    }

    /**
     * Semua item resep yang siap dikirim, berkunci STABIL: `nonRacikan:{productId}` / `racikan:{noRacikan}`
     * (obat sama diresepkan dua kali → akhiran #2). Isinya: potongan payload + ringkasan untuk peta dispense.
     *
     * @return array<string, array{payload: array, ringkas: array}>
     */
    private function itemResepPerKunci(string $noKunjungan, array $obatList, array $racikanList): array
    {
        $itemPerKunci = [];
        $jumlahPerKunci = [];
        foreach ($obatList as $urutanObat => $obat) {
            $itemId = "{$noKunjungan}-" . ($urutanObat + 1);
            $itemPerKunci[$this->kunciUnik('nonRacikan:' . $obat['productId'], $jumlahPerKunci)] = [
                'payload' => [
                    'registrationId' => $obat['code'], 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => $obat['code'], 'medicationDisplay' => $obat['display'],
                    'medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound',
                    'prescriptionItemId' => $itemId,
                    // Aturan pakai sebagai teks signa e-resep (tanpa menafsir ke timing terstruktur).
                    'dosageInstruction' => $obat['signa'] !== '' ? [['text' => $obat['signa']]] : [],
                    'dispenseRequest' => [], 'reasonReference' => [],
                ],
                'ringkas' => ['jenis' => 'nonRacikan', 'kunci' => $obat['productId'], 'kode' => $obat['code'], 'display' => $obat['display'], 'qty' => $obat['qty']],
            ];
        }

        // Racikan: campurannya tak punya kode KFA; yang ber-KFA tiap bahannya. Grup yang bahannya tak lengkap
        // TIDAK dikirim (dilaporkan pemanggil).
        $urutanRacikan = 0;
        foreach ($racikanList as $grupRacikan) {
            if (!$grupRacikan['siap']) {
                continue;
            }
            $itemId = "{$noKunjungan}-" . (count($obatList) + (++$urutanRacikan));
            $namaRacikan = 'Racikan ' . $grupRacikan['noRacikan'] . ' (' . $grupRacikan['jumlahBahan'] . ' bahan)';
            $itemPerKunci[$this->kunciUnik('racikan:' . $grupRacikan['noRacikan'], $jumlahPerKunci)] = [
                'payload' => [
                    'registrationId' => "RACIKAN-{$itemId}", 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => '', 'medicationDisplay' => $namaRacikan,
                    'ingredient' => E02MedicationCompoundKfa::fhirIngredient($grupRacikan['bahanList']),
                    'medicationTypeCode' => 'SD', 'medicationTypeDisplay' => 'Compound',
                    'prescriptionItemId' => $itemId,
                    'dosageInstruction' => [], 'dispenseRequest' => [], 'reasonReference' => [],
                ],
                'ringkas' => ['jenis' => 'racikan', 'kunci' => $grupRacikan['noRacikan'], 'kode' => '', 'display' => $namaRacikan, 'qty' => 1],
            ];
        }

        return $itemPerKunci;
    }

    /**
     * Obat TANPA productId sengaja ikut dilaporkan sebagai baris tersendiri: obat itu TIDAK akan
     * berangkat, dan tak ada pesan galat apa pun untuknya.
     */
    public function teksPratinjauKosong(): string
    {
        return 'Tidak ada obat ber-KFA yang siap dikirim — cek productId di Master Obat.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $obatTanpaKfa = 0;
        $pratinjauResepList = [];
        foreach (E01MedicationKfa::nonRacikanList($konteks->dataKunjungan, $obatTanpaKfa) as $urutanObat => $obat) {
            $pratinjauResepList[] = [
                'label' => 'Obat ' . ($urutanObat + 1),
                'nilai' => (string) ($obat['display'] ?? '-'),
                'ket' => 'KFA ' . ($obat['code'] ?? '-') . ' · qty ' . ($obat['qty'] ?? 1),
            ];
        }
        if ($obatTanpaKfa > 0) {
            $pratinjauResepList[] = [
                'label' => 'TIDAK dikirim',
                'nilai' => $obatTanpaKfa . ' obat tanpa kode KFA',
                'ket' => 'productId kosong di Master Obat — dilewati diam-diam oleh pengiriman',
            ];
        }

        return $pratinjauResepList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        $jumlahTerkirim = count($konteks->satuSehat('medicationRequestIds', []));
        $ringkasRacikan = E02MedicationCompoundKfa::ringkas($dataKunjunganRj);
        $obatTanpaKfa = 0;
        $siapKirim = count(E01MedicationKfa::nonRacikanList($dataKunjunganRj, $obatTanpaKfa));

        $catatanList = [KeadaanKartu::catatan("Non-racikan: {$siapKirim} siap kirim.")];
        if ($ringkasRacikan['siap'] > 0) {
            $catatanList[] = KeadaanKartu::catatan("Racikan: {$ringkasRacikan['siap']} siap kirim.");
        }
        if ($ringkasRacikan['takSiap'] > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$ringkasRacikan['takSiap']} racikan bahannya belum ber-KFA.", 'peringatan');
        }
        if ($obatTanpaKfa > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$obatTanpaKfa} obat belum ber-KFA di Master Obat.", 'peringatan');
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
        }

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }
}

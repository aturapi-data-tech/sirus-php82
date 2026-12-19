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

    public function keyMilik(): array
    {
        return ['medicationRequestIds', 'medicationRequestItems'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw new \DomainException('Kirim Encounter terlebih dahulu.');
        if (!empty($konteks->satuSehat('medicationRequestIds'))) {
            return HasilKirim::info('Resep obat sudah pernah dikirim.');
        }

        $data = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($data);
        $tanggalResep = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();
        $organizationId = config('satusehat.organization_id');
        $namaDokter = (string) ($data['drDesc'] ?? '');
        $namaPasien = (string) ($data['regName'] ?? '');

        $obatTanpaKfa = 0;
        $obatList = E01MedicationKfa::nonRacikanList($data, $obatTanpaKfa);
        $racikanList = E02MedicationCompoundKfa::grupList($data);
        $adaRacikanSiap = array_filter($racikanList, fn($grup) => $grup['siap']) !== [];
        if (empty($obatList) && !$adaRacikanSiap) {
            throw new \DomainException('Tidak ada obat yang bisa dikirim: belum ada padanan kode KFA di Master Obat.');
        }

        // Bagian payload yang sama untuk non-racikan & racikan.
        $payloadBersama = [
            'orgId' => $organizationId, 'prescriptionId' => $konteks->noKunjungan,
            'patientId' => $ihsPasien, 'patientName' => $namaPasien,
            'encounterId' => $encounterId, 'requesterId' => $ihsDokter, 'requesterName' => $namaDokter,
            'authoredOn' => $tanggalResep, 'category' => 'outpatient',
            // Playbook RJ 16b: resep aktif (default trait 'completed' keliru untuk resep baru).
            'status' => 'active',
            'medicationFormCode' => 'BS066', 'medicationFormDisplay' => 'Tablet',
        ];

        $medicationRequestIdList = [];
        $medicationRequestItemList = [];
        $racikanTerkirim = 0;
        $racikanGagalList = [];
        try {
            foreach ($obatList as $indeks => $obat) {
                $itemId = "{$konteks->noKunjungan}-" . ($indeks + 1);
                $respons = $this->createMedicationRequest($payloadBersama + [
                    'registrationId' => $obat['code'], 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => $obat['code'], 'medicationDisplay' => $obat['display'],
                    'medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound',
                    'prescriptionItemId' => $itemId,
                    // Aturan pakai sebagai teks signa e-resep (tanpa menafsir ke timing terstruktur).
                    'dosageInstruction' => $obat['signa'] !== '' ? [['text' => $obat['signa']]] : [],
                    'dispenseRequest' => [], 'reasonReference' => [],
                ]);
                if (!empty($respons['id'])) {
                    $medicationRequestIdList[] = $respons['id'];
                    // Peta eksplisit untuk MedicationDispense: tanpa ini dispense harus menebak pasangan
                    // resepnya lewat urutan daftar.
                    $medicationRequestItemList[] = [
                        'id' => $respons['id'], 'jenis' => 'nonRacikan', 'kunci' => $obat['productId'],
                        'kode' => $obat['code'], 'display' => $obat['display'], 'qty' => $obat['qty'],
                    ];
                }
            }

            // Racikan: campurannya tak punya kode KFA; yang ber-KFA tiap bahannya.
            // Grup yang bahannya tak lengkap TIDAK dikirim dan dilaporkan apa adanya.
            foreach ($racikanList as $grup) {
                if (!$grup['siap']) {
                    $racikanGagalList[] = "{$grup['noRacikan']} ({$grup['alasan']})";
                    continue;
                }
                $itemId = "{$konteks->noKunjungan}-" . (count($medicationRequestIdList) + 1);
                $namaRacikan = 'Racikan ' . $grup['noRacikan'] . ' (' . $grup['jumlahBahan'] . ' bahan)';
                $respons = $this->createMedicationRequest($payloadBersama + [
                    'registrationId' => "RACIKAN-{$itemId}", 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => '', 'medicationDisplay' => $namaRacikan,
                    'ingredient' => E02MedicationCompoundKfa::fhirIngredient($grup['bahanList']),
                    'medicationTypeCode' => 'SD', 'medicationTypeDisplay' => 'Compound',
                    'prescriptionItemId' => $itemId,
                    'dosageInstruction' => [], 'dispenseRequest' => [], 'reasonReference' => [],
                ]);
                if (!empty($respons['id'])) {
                    $medicationRequestIdList[] = $respons['id'];
                    $medicationRequestItemList[] = [
                        'id' => $respons['id'], 'jenis' => 'racikan', 'kunci' => $grup['noRacikan'],
                        'kode' => '', 'display' => $namaRacikan, 'qty' => 1,
                    ];
                    $racikanTerkirim++;
                }
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT, lalu galatnya diteruskan ke MesinKirim.
            // Tanpa ini id-nya hangus dan percobaan berikutnya menumpuk resource yatim. Dibungkus try sendiri
            // supaya kegagalan menyimpan tidak menutupi galat aslinya.
            try {
                $konteks->simpan(['medicationRequestIds' => $medicationRequestIdList, 'medicationRequestItems' => $medicationRequestItemList]);
            } catch (\Throwable) {
            }
            throw $exception;
        }

        $konteks->simpan(['medicationRequestIds' => $medicationRequestIdList, 'medicationRequestItems' => $medicationRequestItemList]);

        // Yang tak terkirim WAJIB dilaporkan — lihat catatan App\Support\EresepJson.
        $pesan = 'Resep obat berhasil dikirim (' . count($medicationRequestIdList) . ' item).';
        if ($racikanTerkirim > 0) {
            $pesan .= " Termasuk {$racikanTerkirim} obat racikan.";
        }
        if ($racikanGagalList !== []) {
            $pesan .= ' ' . count($racikanGagalList) . ' racikan tidak dikirim — ' . implode('; ', $racikanGagalList) . '.';
        }
        if ($obatTanpaKfa > 0) {
            $pesan .= " {$obatTanpaKfa} obat dilewati karena belum ada kode KFA di Master Obat.";
        }

        return HasilKirim::sukses($pesan);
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
        $barisList = [];
        foreach (E01MedicationKfa::nonRacikanList($konteks->dataKunjungan, $obatTanpaKfa) as $urutan => $obat) {
            $barisList[] = [
                'label' => 'Obat ' . ($urutan + 1),
                'nilai' => (string) ($obat['display'] ?? '-'),
                'ket' => 'KFA ' . ($obat['code'] ?? '-') . ' · qty ' . ($obat['qty'] ?? 1),
            ];
        }
        if ($obatTanpaKfa > 0) {
            $barisList[] = [
                'label' => 'TIDAK dikirim',
                'nilai' => $obatTanpaKfa . ' obat tanpa kode KFA',
                'ket' => 'productId kosong di Master Obat — dilewati diam-diam oleh pengiriman',
            ];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $data = $konteks->dataKunjungan;
        $jumlahTerkirim = count($konteks->satuSehat('medicationRequestIds', []));
        $ringkasRacikan = E02MedicationCompoundKfa::ringkas($data);
        $obatTanpaKfa = 0;
        $siapKirim = count(E01MedicationKfa::nonRacikanList($data, $obatTanpaKfa));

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

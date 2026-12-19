<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationDispense (KFA)
// │ Jalur       : RJ
// │ Arah data   : satusehat.medicationRequestItems (E03MedicationRequestItem) + eresepRacikan (bahan KFA)
// │               · taskIdPelayanan.taskId6 (whenPrepared) / taskId7 (whenHandedOver)
// │ Menunjuk ke : Patient · Encounter · MedicationRequest (authorizingPrescription) · Practitioner (performer)
// │ Urutan kirim: sesudah allergy; butuh medication-request sudah terkirim
// │ Simpan key  : satusehat.medicationDispenseIds
// │ Dipakai oleh: kartu umum (modal SATUSEHAT RJ), Kirim Semua
// │ Catatan     : ASUMSI (MVP) — dispense sesungguhnya terjadi di alur APOTEK; performer = IHS dokter
// │               (belum ada IHS apoteker); quantity = qty e-resep; item tanpa KFA / racikan tak lengkap dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationDispenseTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\E02MedicationCompoundKfa;
use App\Support\Terminologi\E03MedicationRequestItem;

/**
 * Obat dibawa pulang RJ. Tiap penyerahan ditautkan ke MedicationRequest-nya lewat peta yang dicatat
 * saat resep dikirim (bukan URUTAN daftar — geser satu item saja, obat tertaut ke resep yang salah).
 * Peta tak bisa dipastikan → dibatalkan. Sekali terkirim (medicationDispenseIds terisi) tidak dikirim ulang.
 */
class MedicationDispenseRj extends LangkahKirim
{
    use MedicationDispenseTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'medication-dispense';
    }

    public function judul(): string
    {
        return 'Medication Dispense';
    }

    public function keterangan(): string
    {
        return 'Obat dibawa pulang (butuh resep dikirim dulu).';
    }

    public function keyMilik(): array
    {
        return ['medicationDispenseIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw new \DomainException('Kirim Encounter terlebih dahulu.');
        if (empty($konteks->satuSehat('medicationRequestIds'))) {
            throw new \DomainException('Kirim Resep (MedicationRequest) terlebih dahulu.');
        }
        if (!empty($konteks->satuSehat('medicationDispenseIds'))) {
            return HasilKirim::info('Obat pulang sudah pernah dikirim.');
        }

        $data = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->sumberDataRj->ihsDokter($data) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');
        $organizationId = config('satusehat.organization_id');
        $namaPasien = (string) ($data['regName'] ?? '');

        // Jam layanan apotek yang sebenarnya (task 6 = resep disiapkan, task 7 = obat diserahkan), bukan jam
        // klik. Satu terisi → dipakai untuk keduanya; dua-duanya kosong → dibatalkan (jam sekarang tidak relevan).
        $taskIdPelayanan = $data['taskIdPelayanan'] ?? [];
        $jamSiap = trim((string) ($taskIdPelayanan['taskId6'] ?? '')) ?: trim((string) ($taskIdPelayanan['taskId7'] ?? ''));
        $jamSerah = trim((string) ($taskIdPelayanan['taskId7'] ?? '')) ?: $jamSiap;
        if ($jamSiap === '') {
            throw new \DomainException('Jam penyiapan/penyerahan obat (task 6/7 Apotek) belum tercatat — selesaikan pelayanan di Apotek dulu.');
        }
        $jamSiapIso = $this->sumberDataRj->tanggal($jamSiap, 'Jam penyiapan obat (task 6)')->toIso8601String();
        $jamSerahIso = $this->sumberDataRj->tanggal($jamSerah, 'Jam penyerahan obat (task 7)')->toIso8601String();

        // Resep yang dikirim sebelum peta item ada disusun ulang dari urutan pengirimannya (non-racikan dulu,
        // lalu racikan) — dan ditolak bila jumlahnya tak cocok, daripada memasangkan obat ke resep yang salah.
        $itemList = $this->itemResep($konteks);
        if (empty($itemList)) {
            throw new \DomainException('Rincian item resep tak bisa dipastikan (daftar obat berubah setelah resep dikirim). Dispense dibatalkan.');
        }

        $racikanPerNomor = [];
        foreach (E02MedicationCompoundKfa::grupList($data) as $grup) {
            $racikanPerNomor[$grup['noRacikan']] = $grup;
        }

        $medicationDispenseIdList = [];
        $dilewatiList = [];
        try {
            foreach ($itemList as $indeks => $itemResep) {
                $adalahRacikan = ($itemResep['jenis'] ?? '') === 'racikan';
                $ingredient = [];
                if ($adalahRacikan) {
                    $grup = $racikanPerNomor[$itemResep['kunci']] ?? null;
                    if ($grup === null || !$grup['siap']) {
                        $dilewatiList[] = 'racikan ' . $itemResep['kunci'];
                        continue;
                    }
                    $ingredient = E02MedicationCompoundKfa::fhirIngredient($grup['bahanList']);
                }

                $itemId = "{$konteks->noKunjungan}-" . ($indeks + 1);
                $jumlahObat = (int) ($itemResep['qty'] ?? 1) ?: 1;
                $respons = $this->createMedicationDispense([
                    'orgId' => $organizationId,
                    'registrationId' => $adalahRacikan ? "RACIKAN-{$itemId}" : $itemResep['kode'],
                    'prescriptionItemId' => $itemId,
                    'medContainedId' => "meddisp-{$itemId}",
                    'medicationCode' => $itemResep['kode'], 'medicationDisplay' => $itemResep['display'],
                    'ingredient' => $ingredient,
                    'medicationFormCode' => 'BS066', 'medicationFormDisplay' => 'Tablet',
                    'medicationTypeCode' => $adalahRacikan ? 'SD' : 'NC',
                    'medicationTypeDisplay' => $adalahRacikan ? 'Compound' : 'Non-compound',
                    'patientId' => $ihsPasien, 'patientName' => $namaPasien, 'encounterId' => $encounterId,
                    'status' => 'completed', 'category' => 'outpatient',
                    'whenPrepared' => $jamSiapIso, 'whenHandedOver' => $jamSerahIso,
                    'performer' => [['actor' => ['reference' => "Practitioner/{$ihsDokter}"]]],
                    'dosageInstruction' => [],
                    'authorizingPrescription' => ['reference' => "MedicationRequest/{$itemResep['id']}"],
                    // Satuan v3-orderableDrugForm — CodeSystem kfa-satuan DITOLAK SATUSEHAT (RuleNumber 10050).
                    'quantity' => ['value' => $jumlahObat, 'unit' => 'Tablet', 'system' => 'http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm', 'code' => 'TAB'],
                    // daysSupply TIDAK dikirim — dulu di-hardcode 1 hari (angka karangan).
                    'receiver' => ['reference' => "Patient/{$ihsPasien}", 'display' => $namaPasien],
                ]);
                if (!empty($respons['id'])) {
                    $medicationDispenseIdList[] = $respons['id'];
                }
            }
        } catch (\Throwable $exception) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT, lalu galatnya diteruskan ke MesinKirim.
            // Dibungkus try sendiri supaya kegagalan menyimpan tidak menutupi galat aslinya.
            try {
                $konteks->simpan(['medicationDispenseIds' => $medicationDispenseIdList]);
            } catch (\Throwable) {
            }
            throw $exception;
        }

        $konteks->simpan(['medicationDispenseIds' => $medicationDispenseIdList]);
        $pesan = 'Obat pulang berhasil dikirim (' . count($medicationDispenseIdList) . ' item).';
        if ($dilewatiList !== []) {
            $pesan .= ' Dilewati: ' . implode(', ', $dilewatiList) . '.';
        }

        return HasilKirim::sukses($pesan);
    }

    /** Obat yang AKAN diserahkan, memakai peta yang SAMA dengan kirim(); peta kosong → kirim() membatalkan diri. */
    public function teksPratinjauKosong(): string
    {
        return 'Resep belum dikirim atau rincian itemnya tak bisa dipastikan — Dispense akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $barisList = [];
        foreach ($this->itemResep($konteks) as $urutan => $itemResep) {
            $jenis = ($itemResep['jenis'] ?? '') === 'racikan' ? 'Racikan' : 'Non-racikan';
            $barisList[] = [
                'label' => $jenis . ' ' . ($urutan + 1),
                'nilai' => (string) ($itemResep['display'] ?? ($itemResep['kunci'] ?? '-')),
                'ket' => trim('qty ' . ($itemResep['qty'] ?? 1) . ' · ' . ($itemResep['kode'] ? 'KFA ' . $itemResep['kode'] : 'racikan')),
            ];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count($konteks->satuSehat('medicationDispenseIds', []));
        $adaResep = !empty($konteks->satuSehat('medicationRequestIds'));
        $catatanList = match (true) {
            $jumlahTerkirim > 0 => [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')],
            !$adaResep => [KeadaanKartu::catatan('Kirim Resep dulu', 'peringatan')],
            default => [],
        };

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId') && $adaResep,
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    /** Peta item resep → MedicationRequest (key milik langkah medication-request, hanya dibaca). */
    private function itemResep(KonteksKirim $konteks): array
    {
        return E03MedicationRequestItem::ambil([
            'medicationRequestItems' => $konteks->satuSehat('medicationRequestItems', []),
            'medicationRequestIds' => $konteks->satuSehat('medicationRequestIds', []),
        ], $konteks->dataKunjungan);
    }
}

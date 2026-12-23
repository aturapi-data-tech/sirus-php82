<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationDispense (KFA)
// │ Jalur       : RI
// │ Arah data   : satusehat.medicationRequestItems (E03MedicationRequestItem) + medicationRequestIdPerItem (lembar asal)
// │               · eresepRacikan per lembar (E02MedicationCompoundKfa: bahan KFA + qty)
// │               · eresepHdr[] per lembar (E01MedicationKfa: kode, nama, qty, taskIdPelayanan.taskId6 = whenPrepared /
// │               taskId7 = whenHandedOver) · drId DPJP → dr_uuid (performer)
// │ Menunjuk ke : Patient · Encounter · MedicationRequest (authorizingPrescription) · Practitioner (DPJP)
// │ Urutan kirim: sesudah medication-request (WAJIB sudah terkirim)
// │ Simpan key  : satusehat.medicationDispenseIds (daftar lama, tetap diisi) · medicationDispenseIdPerResep (baru)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-medication-dispense (2026-12-20). Payload sama
// │               (MedicationDispenseTrait::createMedicationDispense, category inpatient); racikan ikut sejak 2026-12-21
// │               sebagai compound (pola RJ/UGD). Jam per LEMBAR: task 6/7 lembar resepnya; satu terisi → dipakai keduanya; dua-duanya kosong →
// │               obat dilewati & dilaporkan (dicoba lagi pada kiriman berikutnya). Tambahan model langkah (pola
// │               MedicationDispenseUgd): peta id per resep (kunci = id MedicationRequest) → lembar yang diserahkan
// │               belakangan ikut terkirim, kirim ulang tidak menggandakan. Pasangan resep → obat: resep ber-peta
// │               (medicationRequestIdPerItem) lewat kunci lembar; resep kartu lama lewat urutan (cara kartu lama),
// │               productId wajib cocok. TANPA sidik. Data lama (medicationDispenseIds tanpa peta) → "sudah pernah
// │               dikirim", TIDAK dikirim ulang. ASUMSI (MVP) — performer = IHS DPJP (belum ada IHS apoteker).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationDispenseTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\E02MedicationCompoundKfa;
use App\Support\Terminologi\E03MedicationRequestItem;
use App\Support\Terminologi\E05MedicationFormTakar;

/**
 * Obat diserahkan RI. Tiap penyerahan ditautkan ke MedicationRequest-nya lewat peta yang dicatat saat resep dikirim;
 * jamnya = task 6/7 lembar resep obat itu. Racikan = satu penyerahan compound berisi bahan ber-KFA.
 */
class MedicationDispenseRi extends LangkahKirim
{
    use MedicationDispenseTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'medication-dispense';
    }

    public function judul(): string
    {
        return 'Obat Diserahkan (Medication Dispense)';
    }

    public function keterangan(): string
    {
        return 'Obat diserahkan (butuh resep dikirim dulu).';
    }

    /** Peta per resep; kirim() hanya membaca sampai titik kirim → kartu bisa menandai resep baru ("Kirim Update"). */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['medicationDispenseIds', 'medicationDispenseIdPerResep', 'medicationDispenseSidikPerResep'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if (empty($konteks->satuSehat('medicationRequestIds'))) {
            throw new PrasyaratBelumTerkirim('Kirim Resep (MedicationRequest) terlebih dahulu.');
        }
        $petaIdDispensePerResep = (array) $konteks->satuSehat('medicationDispenseIdPerResep', []);
        if ($petaIdDispensePerResep === [] && !empty($konteks->satuSehat('medicationDispenseIds'))) {
            // Dikirim kartu Volt lama (tanpa peta per item): tak bisa dipastikan obat mana yang sudah diserahkan.
            return HasilKirim::sudahTerkirim('Obat diserahkan sudah pernah dikirim.');
        }

        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong.');
        $organizationId = config('satusehat.organization_id');
        $namaPasien = (string) ($dataKunjunganRi['regName'] ?? '');

        $pasanganResepList = $this->pasanganResepObat($konteks);
        if ($pasanganResepList['obatPerIdResep'] === []) {
            throw new \DomainException('Tidak ada obat ber-KFA untuk diserahkan.'
                . ($pasanganResepList['takTerpasangList'] !== [] ? ' Resep tak bisa dipasangkan ke obatnya: ' . implode('; ', $pasanganResepList['takTerpasangList']) . '.' : ''));
        }

        // Kunci item = id MedicationRequest pasangannya: satu resep diserahkan satu kali. Obat yang lembarnya belum
        // punya jam task 6/7 dilewati (tidak masuk peta) → ikut terkirim begitu Apotek mencatat jamnya.
        $itemPerKunci = [];
        $tanpaJamSerahList = [];
        foreach ($pasanganResepList['obatPerIdResep'] as $idMedicationRequest => $pasanganResep) {
            $obat = $pasanganResep['obat'];
            $taskIdPelayananLembar = $obat['taskIdPelayanan'] ?? [];
            $jamSiap = trim((string) ($taskIdPelayananLembar['taskId6'] ?? '')) ?: trim((string) ($taskIdPelayananLembar['taskId7'] ?? ''));
            $jamSerah = trim((string) ($taskIdPelayananLembar['taskId7'] ?? '')) ?: $jamSiap;
            if ($jamSiap === '') {
                $tanpaJamSerahList[] = $obat['display'] . ' (resep ' . ($obat['resepDate'] ?? '-') . ')';
                continue;
            }
            $itemPerKunci[(string) $idMedicationRequest] = [
                'nomor' => $pasanganResep['nomor'],
                'obat' => $obat,
                'jamSiap' => $this->sumberDataRi->tanggal($jamSiap, "Jam penyiapan obat {$obat['display']} (task 6)")->toIso8601String(),
                'jamSerah' => $this->sumberDataRi->tanggal($jamSerah, "Jam penyerahan obat {$obat['display']} (task 7)")->toIso8601String(),
            ];
        }

        $hasilPerItem = $this->kirimPerItem($petaIdDispensePerResep, $itemPerKunci,
            function (array $itemPenyerahanObat, string $idMedicationRequest) use ($konteks, $organizationId, $ihsPasien, $namaPasien, $encounterId, $ihsDpjp): string {
                $obat = $itemPenyerahanObat['obat'];
                // Nomor item SAMA dengan identifier prescription-item MedicationRequest pasangannya.
                $itemId = "{$konteks->noKunjungan}-{$itemPenyerahanObat['nomor']}";
                $adalahRacikan = isset($obat['bahanList']);
                $responsMedicationDispense = $this->createMedicationDispense(E05MedicationFormTakar::bentuk($obat['takar'])
                    + ($adalahRacikan ? E02MedicationCompoundKfa::jenis($obat) : ['medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound']) + [
                    'orgId' => $organizationId, 'registrationId' => $adalahRacikan ? "RACIKAN-{$itemId}" : $obat['code'], 'prescriptionItemId' => $itemId,
                    'medContainedId' => "meddisp-{$itemId}",
                    'medicationCode' => $obat['code'], 'medicationDisplay' => $obat['display'],
                    'ingredient' => $adalahRacikan ? E02MedicationCompoundKfa::fhirIngredient($obat, diserahkan: true) : [],
                    'patientId' => $ihsPasien, 'patientName' => $namaPasien, 'encounterId' => $encounterId,
                    'status' => 'completed', 'category' => 'inpatient',
                    'whenPrepared' => $itemPenyerahanObat['jamSiap'], 'whenHandedOver' => $itemPenyerahanObat['jamSerah'],
                    'performer' => [['actor' => ['reference' => "Practitioner/{$ihsDpjp}"]]],
                    'dosageInstruction' => [],
                    'authorizingPrescription' => ['reference' => "MedicationRequest/{$idMedicationRequest}"],
                    // Satuan v3-orderableDrugForm — CodeSystem kfa-satuan DITOLAK SATUSEHAT (RuleNumber 10050).
                    'quantity' => E05MedicationFormTakar::jumlah($adalahRacikan ? ($obat['qty'] ?? 1) : max(1, $obat['qty']), $obat['takar']),
                    // daysSupply TIDAK dikirim — dulu di-hardcode 1 hari (angka karangan).
                    'receiver' => ['reference' => "Patient/{$ihsPasien}", 'display' => $namaPasien],
                ]);

                return (string) ($responsMedicationDispense['id'] ?? '');
            },
            fn(array $petaIdDispensePerResep, array $sidikPenyerahanObatPerResep) => $konteks->simpan(['medicationDispenseIdPerResep' => $petaIdDispensePerResep,
                'medicationDispenseIds' => array_values($petaIdDispensePerResep), 'medicationDispenseSidikPerResep' => $sidikPenyerahanObatPerResep]),
            // Sidik per resep: jumlah/obat/jam berubah sesudah diserahkan → PUT ke MedicationDispense yang sama.
            (array) $konteks->satuSehat('medicationDispenseSidikPerResep', []));

        $catatanHasilKirim = ($tanpaJamSerahList !== []
                ? ' ' . count($tanpaJamSerahList) . ' obat dilewati — jam penyiapan/penyerahan (task 6/7 Apotek) belum tercatat: ' . implode('; ', $tanpaJamSerahList) . '.' : '')
            . ($pasanganResepList['takTerpasangList'] !== [] ? ' Resep tak bisa dipasangkan ke obatnya (dilewati): ' . implode('; ', $pasanganResepList['takTerpasangList']) . '.' : '')
            . ($hasilPerItem['tanpaIdList'] !== [] ? ' ' . count($hasilPerItem['tanpaIdList']) . ' obat dijawab SATUSEHAT tanpa id — dicoba lagi pada kiriman berikutnya.' : '');
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id MedicationDispense.' . $catatanHasilKirim);
            }
            if ($hasilPerItem['petaId'] === []) {
                throw new \DomainException('Tidak ada obat yang bisa diserahkan.' . $catatanHasilKirim);
            }
            if ($tanpaJamSerahList !== []) {
                // Sebagian sudah diserahkan, sisanya menunggu jam Apotek — bukan "semua sudah terkirim".
                return HasilKirim::info('Belum ada obat baru yang bisa diserahkan.' . $catatanHasilKirim);
            }

            return HasilKirim::sudahTerkirim('Semua obat sudah tercatat diserahkan.' . $catatanHasilKirim);
        }

        $pesanHasilKirim = 'Obat diserahkan berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem) . ').' . $catatanHasilKirim;

        return $tanpaJamSerahList === [] ? HasilKirim::sukses($pesanHasilKirim) : HasilKirim::peringatan($pesanHasilKirim);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Resep belum dikirim atau rincian itemnya tak bisa dipastikan — Dispense akan ditolak.';
    }

    /** Obat yang AKAN diserahkan, memakai peta item resep yang SAMA dengan kartu lama (E03MedicationRequestItem). */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauPenyerahanObatRiList = [];
        $obatPerIdResep = $this->pasanganResepObat($konteks)['obatPerIdResep'];
        foreach ($this->itemResep($konteks) as $urutanItemResep => $itemResep) {
            $jenisResep = ($itemResep['jenis'] ?? '') === 'racikan' ? 'Racikan' : 'Non-racikan';
            // Jumlah dari pasangan e-resepnya: resep lama mencatat qty racikan selalu 1.
            $jumlahObat = $obatPerIdResep[(string) ($itemResep['id'] ?? '')]['obat']['qty'] ?? ($itemResep['qty'] ?? 1);
            $pratinjauPenyerahanObatRiList[] = [
                'label' => $jenisResep . ' ' . ($urutanItemResep + 1),
                'nilai' => (string) ($itemResep['display'] ?? ($itemResep['kunci'] ?? '-')),
                'ket' => trim('qty ' . $jumlahObat . ' · ' . ($itemResep['kode'] ? 'KFA ' . $itemResep['kode'] : 'racikan')),
            ];
        }

        return $pratinjauPenyerahanObatRiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('medicationDispenseIds', []));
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

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** Peta item resep → MedicationRequest (key milik langkah medication-request, hanya dibaca) + nomor item. */
    private function itemResep(KonteksKirim $konteks): array
    {
        return E03MedicationRequestItem::lengkapiNomor(E03MedicationRequestItem::ambil([
            'medicationRequestItems' => $konteks->satuSehat('medicationRequestItems', []),
            'medicationRequestIds' => $konteks->satuSehat('medicationRequestIds', []),
        ], $konteks->dataKunjungan), $konteks->dataKunjungan);
    }

    /**
     * Pasangan resep terkirim → obat / grup racikan e-resep sekarang (membawa jam task 6/7 lembarnya):
     *  - resep yang tercatat di medicationRequestIdPerItem → lewat kunci lembar (MedicationRequestRi::itemPerLembar);
     *  - resep kartu lama (tanpa peta) → obat ke-n = resep ke-n menurut jenisnya (racikan: hanya grup yang siap,
     *    karena hanya itu yang dulu dikirim), dan productId / nomor racikan WAJIB sama — beda berarti e-resep berubah sesudah resep dikirim, resep itu dilewati & dilaporkan.
     *
     * @return array{obatPerIdResep: array<string, array{nomor: int, obat: array}>, takTerpasangList: list<string>}
     */
    private function pasanganResepObat(KonteksKirim $konteks): array
    {
        $itemPerLembar = MedicationRequestRi::itemPerLembar($konteks->dataKunjungan);
        $racikanSiapPerKunci = array_filter($itemPerLembar['racikan'], fn(array $grupRacikan) => $grupRacikan['siap']);
        $obatPerJenis = ['nonRacikan' => $itemPerLembar['nonRacikan'], 'racikan' => $racikanSiapPerKunci];
        $kunciItemPerIdResep = array_flip(array_map('strval', (array) $konteks->satuSehat('medicationRequestIdPerItem', [])));

        $obatPerIdResep = [];
        $takTerpasangList = [];
        $urutanPerJenis = ['nonRacikan' => 0, 'racikan' => 0];
        foreach ($this->itemResep($konteks) as $itemResep) {
            $jenisResep = ($itemResep['jenis'] ?? '') === 'racikan' ? 'racikan' : 'nonRacikan';
            $idMedicationRequest = (string) ($itemResep['id'] ?? '');
            $kunciItem = $kunciItemPerIdResep[$idMedicationRequest] ?? null;
            $obat = $kunciItem !== null
                ? ($obatPerJenis[$jenisResep][$kunciItem] ?? null)
                : (array_values($obatPerJenis[$jenisResep])[$urutanPerJenis[$jenisResep]] ?? null);
            $urutanPerJenis[$jenisResep]++;
            $kunciObat = (string) ($obat[$jenisResep === 'racikan' ? 'noRacikan' : 'productId'] ?? '');
            if ($idMedicationRequest === '' || $obat === null || $kunciObat !== (string) ($itemResep['kunci'] ?? '')) {
                $takTerpasangList[] = (string) ($itemResep['display'] ?? ($itemResep['kunci'] ?? '-'));
                continue;
            }
            // Campuran racikan tak punya kode KFA → code kosong; yang ber-KFA bahannya (bahanList).
            $obatPerIdResep[$idMedicationRequest] = ['nomor' => (int) $itemResep['nomor'], 'obat' => $obat + ['code' => '']];
        }

        return ['obatPerIdResep' => $obatPerIdResep, 'takTerpasangList' => $takTerpasangList];
    }
}

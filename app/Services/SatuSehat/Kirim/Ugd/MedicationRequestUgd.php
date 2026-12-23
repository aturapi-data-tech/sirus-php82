<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationRequest (KFA; racikan = compound)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.eresep (non-racikan) + eresepRacikan, kode KFA dari immst_products
// │               (E01MedicationKfa · E02MedicationCompoundKfa) · rjDate (authoredOn) · drId → dr_uuid (requester)
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter UGD)
// │ Urutan kirim: sesudah procedure; WAJIB sebelum medication-dispense & telaah-resep
// │ Simpan key  : satusehat.medicationRequestIds · medicationRequestItems (daftar lama, tetap diisi; peta item
// │               untuk Dispense, dibaca resume-medis/telaah-resep) · medicationRequestIdPerItem (baru)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-medication-request (2026-12-20). Payload sama
// │               (MedicationRequestTrait::createMedicationRequest). Tambahan model langkah (pola
// │               MedicationRequestRj): peta id per item → obat yang ditambahkan belakangan ikut terkirim, kirim
// │               ulang tidak menggandakan. TANPA sidik (sama dengan RJ). Data lama (medicationRequestIds tanpa
// │               peta) → "sudah pernah dikirim", TIDAK dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\E01MedicationKfa;
use App\Support\Terminologi\E02MedicationCompoundKfa;
use App\Support\Terminologi\E03MedicationRequestItem;
use App\Support\Terminologi\E05MedicationFormTakar;

/**
 * Resep obat UGD. Non-racikan = satu MedicationRequest per obat ber-KFA; racikan = compound bila SEMUA
 * bahannya ber-KFA. Yang tak terkirim (tanpa KFA / racikan tak lengkap) WAJIB disebut di pesan hasil.
 */
class MedicationRequestUgd extends LangkahKirim
{
    use MedicationRequestTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'medication-request';
    }

    public function judul(): string
    {
        return 'Resep Obat (Medication Request)';
    }

    public function keterangan(): string
    {
        return 'Resep obat (KFA).';
    }

    /** Peta per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai obat baru ("Kirim Update"). */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['medicationRequestIds', 'medicationRequestItems', 'medicationRequestIdPerItem', 'medicationRequestSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdMedicationRequestPerItem = (array) $konteks->satuSehat('medicationRequestIdPerItem', []);
        $itemTersimpanList = array_values((array) $konteks->satuSehat('medicationRequestItems', []));
        if ($petaIdMedicationRequestPerItem === [] && !empty($konteks->satuSehat('medicationRequestIds'))) {
            // Dikirim kartu Volt lama (tanpa peta per item): tak bisa dipastikan obat mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Resep obat sudah pernah dikirim.');
        }

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Dokter boleh kosong (sama dengan kartu lama).
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd);
        $tanggalResepUgd = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();

        $obatTanpaKfa = 0;
        $obatList = E01MedicationKfa::nonRacikanList($dataKunjunganUgd, $obatTanpaKfa);
        $racikanList = E02MedicationCompoundKfa::grupList($dataKunjunganUgd);
        // Nomor item (prescription-item) STABIL: item terkirim memakai nomor tersimpan (data lama disusun ulang),
        // item baru melanjutkan dari nomor terbesar — nomor yang sudah terpakai tak pernah dibagikan lagi.
        $itemTersimpanList = E03MedicationRequestItem::lengkapiNomor($itemTersimpanList, $dataKunjunganUgd);
        $nomorPerIdSatuSehat = array_column($itemTersimpanList, 'nomor', 'id');
        $nomorPerKunciItem = [];
        foreach ($petaIdMedicationRequestPerItem as $kunciItem => $idSatuSehat) {
            if (isset($nomorPerIdSatuSehat[$idSatuSehat])) {
                $nomorPerKunciItem[(string) $kunciItem] = (int) $nomorPerIdSatuSehat[$idSatuSehat];
            }
        }
        $itemPerKunci = $this->itemResepPerKunci($konteks->noKunjungan, $obatList, $racikanList, $nomorPerKunciItem,
            E03MedicationRequestItem::nomorBerikutnya($itemTersimpanList));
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
            'patientId' => $ihsPasien, 'patientName' => (string) ($dataKunjunganUgd['regName'] ?? ''),
            'encounterId' => $encounterId, 'requesterId' => $ihsDokter, 'requesterName' => (string) ($dataKunjunganUgd['drDesc'] ?? ''),
            // Encounter UGD kelasnya EMER (rawat jalan darurat), bukan rawat inap — kategorinya 'outpatient' seperti RJ.
            'authoredOn' => $tanggalResepUgd, 'category' => 'outpatient',
            // Playbook IGD 18b (pola RJ): resep aktif (default trait 'completed' keliru untuk resep baru).
            'status' => 'active',
        ];

        $jumlahRacikanTerkirim = 0;
        $hasilPerItem = $this->kirimPerItem($petaIdMedicationRequestPerItem, $itemPerKunci,
            function (array $itemResep) use ($payloadBersama, &$itemTersimpanList, &$jumlahRacikanTerkirim): string {
                // Dipanggil lewat perbaruiLewat() = update (PUT) item yang sudah terkirim.
                $sedangPerbaruiResep = $this->idPerbaruiSatuSehat !== null;
                $responsMedicationRequest = $this->createMedicationRequest($payloadBersama + $itemResep['payload']);
                $idSatuSehat = (string) ($responsMedicationRequest['id'] ?? '');
                if ($idSatuSehat !== '') {
                    // Peta eksplisit untuk MedicationDispense: tanpa ini dispense harus menebak pasangan
                    // resepnya lewat urutan daftar.
                    $itemResepTersimpanBaru = ['id' => $idSatuSehat] + $itemResep['ringkas'];
                    if ($sedangPerbaruiResep) {
                        // Update: ganti ringkasan item yang sama — jangan menambah baris kembar untuk dispense.
                        $itemTersimpanList = array_map(fn($itemResepTersimpanLama) => ($itemResepTersimpanLama['id'] ?? '') === $idSatuSehat ? $itemResepTersimpanBaru : $itemResepTersimpanLama, $itemTersimpanList);
                    } else {
                        $itemTersimpanList[] = $itemResepTersimpanBaru;
                    }
                    if (!$sedangPerbaruiResep && $itemResep['ringkas']['jenis'] === 'racikan') {
                        $jumlahRacikanTerkirim++;
                    }
                }

                return $idSatuSehat;
            },
            function (array $petaIdMedicationRequestPerItem, array $sidikResepPerItem) use ($konteks, &$itemTersimpanList): void {
                $konteks->simpan([
                    'medicationRequestSidikPerItem' => $sidikResepPerItem,
                    'medicationRequestIdPerItem' => $petaIdMedicationRequestPerItem,
                    'medicationRequestIds' => array_values($petaIdMedicationRequestPerItem),
                    'medicationRequestItems' => $itemTersimpanList,
                ]);
            },
            // Sidik per item: jumlah/signa/aturan pakai berubah sesudah terkirim → PUT ke MedicationRequest yang sama.
            (array) $konteks->satuSehat('medicationRequestSidikPerItem', []));

        // Yang tak terkirim WAJIB dilaporkan — lihat catatan App\Support\EresepJson.
        $catatanList = [];
        if ($jumlahRacikanTerkirim > 0) {
            $catatanList[] = "Termasuk {$jumlahRacikanTerkirim} obat racikan.";
        }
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

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id MedicationRequest.' . $catatanHasilKirim);
            }

            return HasilKirim::sudahTerkirim('Semua obat di resep sudah terkirim.' . $catatanHasilKirim);
        }

        return HasilKirim::sukses('Resep obat berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem) . ').' . $catatanHasilKirim);
    }

    /**
     * Semua item resep yang siap dikirim, berkunci STABIL: `nonRacikan:{productId}` / `racikan:{noRacikan}`
     * (obat sama diresepkan dua kali → akhiran #2). Isinya: potongan payload + ringkasan untuk peta dispense.
     * Nomor item (`{noKunjungan}-{nomor}`) BUKAN posisi di daftar: item terkirim memakai nomor tersimpannya
     * ($nomorPerKunciItem), item baru mendapat $nomorBerikutnya dan seterusnya (non-racikan dulu, lalu racikan).
     * Kunjungan yang belum pernah dikirim → 1, 2, 3, … sama persis dengan penomoran posisi sebelumnya.
     * Dulu nomor = posisi, sehingga obat yang ditambahkan sesudah racikan terkirim bisa mendapat nomor racikan itu.
     *
     * @return array<string, array{payload: array, ringkas: array}>
     */
    private function itemResepPerKunci(string $noKunjungan, array $obatList, array $racikanList, array $nomorPerKunciItem, int $nomorBerikutnya): array
    {
        $itemPerKunci = [];
        $jumlahPerKunci = [];
        foreach ($obatList as $obat) {
            $kunciItem = $this->kunciUnik('nonRacikan:' . $obat['productId'], $jumlahPerKunci);
            $nomorItem = $nomorPerKunciItem[$kunciItem] ?? $nomorBerikutnya++;
            $itemId = "{$noKunjungan}-{$nomorItem}";
            $itemPerKunci[$kunciItem] = [
                'payload' => E05MedicationFormTakar::bentuk($obat['takar']) + [
                    'registrationId' => $obat['code'], 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => $obat['code'], 'medicationDisplay' => $obat['display'],
                    'medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound',
                    'prescriptionItemId' => $itemId,
                    // Aturan pakai sebagai teks signa e-resep (tanpa menafsir ke timing terstruktur).
                    'dosageInstruction' => $obat['signa'] !== '' ? [['text' => $obat['signa']]] : [],
                    'dispenseRequest' => [], 'reasonReference' => [],
                ],
                'ringkas' => ['jenis' => 'nonRacikan', 'kunci' => $obat['productId'], 'kode' => $obat['code'], 'display' => $obat['display'], 'qty' => $obat['qty'], 'nomor' => $nomorItem],
            ];
        }

        // Racikan: campurannya tak punya kode KFA; yang ber-KFA tiap bahannya. Grup yang bahannya tak lengkap
        // TIDAK dikirim (dilaporkan pemanggil).
        foreach ($racikanList as $grupRacikan) {
            if (!$grupRacikan['siap']) {
                continue;
            }
            $kunciItem = $this->kunciUnik('racikan:' . $grupRacikan['noRacikan'], $jumlahPerKunci);
            $nomorItem = $nomorPerKunciItem[$kunciItem] ?? $nomorBerikutnya++;
            $itemId = "{$noKunjungan}-{$nomorItem}";
            $namaRacikan = $grupRacikan['display'];
            $itemPerKunci[$kunciItem] = [
                'payload' => E05MedicationFormTakar::bentuk($grupRacikan['takar']) + E02MedicationCompoundKfa::jenis($grupRacikan) + [
                    'registrationId' => "RACIKAN-{$itemId}", 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => '', 'medicationDisplay' => $namaRacikan,
                    'ingredient' => E02MedicationCompoundKfa::fhirIngredient($grupRacikan),
                    'prescriptionItemId' => $itemId,
                    'dosageInstruction' => $grupRacikan['signa'] !== '' ? [['text' => $grupRacikan['signa']]] : [],
                    'dispenseRequest' => E02MedicationCompoundKfa::dispenseRequest($grupRacikan), 'reasonReference' => [],
                ],
                'ringkas' => ['jenis' => 'racikan', 'kunci' => $grupRacikan['noRacikan'], 'kode' => '', 'display' => $namaRacikan, 'qty' => $grupRacikan['qty'] ?? 1, 'nomor' => $nomorItem],
            ];
        }

        return $itemPerKunci;
    }

    public function teksPratinjauKosong(): string
    {
        return 'Tidak ada obat ber-KFA yang siap dikirim — cek productId di Master Obat.';
    }

    /**
     * Obat TANPA productId sengaja ikut dilaporkan sebagai baris tersendiri: obat itu TIDAK akan
     * berangkat, dan tak ada pesan galat apa pun untuknya.
     */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $obatTanpaKfa = 0;
        $pratinjauResepUgdList = [];
        foreach (E01MedicationKfa::nonRacikanList($konteks->dataKunjungan, $obatTanpaKfa) as $urutanObat => $obat) {
            $pratinjauResepUgdList[] = [
                'label' => 'Obat ' . ($urutanObat + 1),
                'nilai' => (string) ($obat['display'] ?? '-'),
                'ket' => 'KFA ' . ($obat['code'] ?? '-') . ' · qty ' . ($obat['qty'] ?? 1),
            ];
        }
        if ($obatTanpaKfa > 0) {
            $pratinjauResepUgdList[] = [
                'label' => 'TIDAK dikirim',
                'nilai' => $obatTanpaKfa . ' obat tanpa kode KFA',
                'ket' => 'productId kosong di Master Obat — dilewati diam-diam oleh pengiriman',
            ];
        }

        return [...$pratinjauResepUgdList, ...E02MedicationCompoundKfa::pratinjauList($konteks->dataKunjungan)];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('medicationRequestIds', []));
        $ringkasRacikan = E02MedicationCompoundKfa::ringkas($dataKunjunganUgd);
        $obatTanpaKfa = 0;
        $jumlahSiapKirim = count(E01MedicationKfa::nonRacikanList($dataKunjunganUgd, $obatTanpaKfa));

        $catatanList = [KeadaanKartu::catatan("Non-racikan: {$jumlahSiapKirim} siap kirim.")];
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

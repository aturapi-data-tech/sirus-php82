<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationRequest (KFA; racikan = compound)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.eresepHdr[] (per LEMBAR: eresep[] non-racikan + eresepRacikan[]), kode KFA dari
// │               immst_products (E01MedicationKfa · E02MedicationCompoundKfa) · resepDate lembar (authoredOn; kosong →
// │               entryDate) · drId DPJP → dr_uuid (requester, boleh kosong seperti kartu lama)
// │ Menunjuk ke : Patient · Encounter · Practitioner (DPJP)
// │ Urutan kirim: sesudah Encounter; WAJIB sebelum medication-dispense
// │ Simpan key  : satusehat.medicationRequestIds · medicationRequestItems (daftar lama, tetap diisi; peta item untuk
// │               Dispense, dibaca resume-medis/telaah) · medicationRequestIdPerItem (baru)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-medication-request (2026-12-20). Payload sama
// │               (MedicationRequestTrait::createMedicationRequest, category inpatient, status active, signa sebagai
// │               teks). Tambahan model langkah (pola MedicationRequestUgd): peta id per item berkunci LEMBAR —
// │               `lembar{resepNo}:nonRacikan:{productId}` / `lembar{resepNo}:racikan:{noRacikan}` — karena RI
// │               meresepkan obat yang sama tiap hari di lembar berbeda; lembar/obat yang ditambahkan belakangan ikut
// │               terkirim, kirim ulang tidak menggandakan. TANPA sidik (sama dengan RJ/UGD). Data lama
// │               (medicationRequestIds tanpa peta) → "sudah pernah dikirim", TIDAK dikirim ulang (sama kartu lama).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\EresepJson;
use App\Support\Terminologi\E01MedicationKfa;
use App\Support\Terminologi\E02MedicationCompoundKfa;
use App\Support\Terminologi\E03MedicationRequestItem;
use App\Support\Terminologi\E05MedicationFormTakar;

/**
 * Resep obat RI (semua lembar e-resep). Non-racikan = satu MedicationRequest per obat ber-KFA; racikan = compound
 * bila SEMUA bahannya ber-KFA. Yang tak terkirim (tanpa KFA / racikan tak lengkap) WAJIB disebut di pesan hasil.
 */
class MedicationRequestRi extends LangkahKirim
{
    use MedicationRequestTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        return 'Resep obat (KFA), semua lembar e-resep rawat inap.';
    }

    /** Peta per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai obat/lembar baru ("Kirim Update"). */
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

        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // DPJP boleh kosong (sama dengan kartu lama).
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        // authoredOn per lembar resep (resepDate); lembar tanpa tanggal → tanggal masuk rawat inap.
        $tanggalMasukRi = (string) ($dataKunjunganRi['entryDate'] ?? '');

        $itemPerLembar = self::itemPerLembar($dataKunjunganRi);
        // Nomor item (prescription-item) STABIL: item terkirim memakai nomor tersimpan, item baru melanjutkan dari
        // nomor terbesar — nomor yang sudah terpakai tak pernah dibagikan lagi.
        $itemTersimpanList = E03MedicationRequestItem::lengkapiNomor($itemTersimpanList, $dataKunjunganRi);
        $nomorPerIdSatuSehat = array_column($itemTersimpanList, 'nomor', 'id');
        $nomorPerKunciItem = [];
        foreach ($petaIdMedicationRequestPerItem as $kunciItem => $idSatuSehat) {
            if (isset($nomorPerIdSatuSehat[$idSatuSehat])) {
                $nomorPerKunciItem[(string) $kunciItem] = (int) $nomorPerIdSatuSehat[$idSatuSehat];
            }
        }
        $itemPerKunci = $this->itemResepPerKunci($konteks->noKunjungan, $itemPerLembar, $tanggalMasukRi, $nomorPerKunciItem,
            E03MedicationRequestItem::nomorBerikutnya($itemTersimpanList));
        $racikanGagalList = [];
        foreach ($itemPerLembar['racikan'] as $grupRacikan) {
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
            'patientId' => $ihsPasien, 'patientName' => (string) ($dataKunjunganRi['regName'] ?? ''),
            'encounterId' => $encounterId, 'requesterId' => $ihsDpjp, 'requesterName' => (string) ($dataKunjunganRi['drDesc'] ?? ''),
            'category' => 'inpatient',
            // Playbook RI 16b (pola RJ/UGD): resep aktif.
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
                    // Peta eksplisit untuk MedicationDispense: tanpa ini dispense harus menebak pasangan resepnya
                    // lewat urutan daftar.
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
        if ($itemPerLembar['obatTanpaKfa'] > 0) {
            $catatanList[] = "{$itemPerLembar['obatTanpaKfa']} obat dilewati karena belum ada kode KFA di Master Obat.";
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
     * Obat non-racikan ber-KFA & grup racikan, PER LEMBAR resep, berkunci stabil:
     * `lembar{resepNo}:nonRacikan:{productId}` / `lembar{resepNo}:racikan:{noRacikan}` (kemunculan berikutnya di lembar
     * yang sama → akhiran #2). Lembar tanpa resepNo → `lembarKe{urutan}`. Urutan keluaran = urutan global
     * E01MedicationKfa::nonRacikanList / E02MedicationCompoundKfa::grupList (lembar demi lembar) — urutan yang dipakai
     * kartu lama untuk menomori item, dan yang dipakai MedicationDispenseRi memasangkan resep lama ke obatnya.
     * Dipakai juga MedicationDispenseRi (jam task 6/7 per lembar).
     *
     * @return array{nonRacikan: array<string, array>, racikan: array<string, array>, obatTanpaKfa: int}
     */
    public static function itemPerLembar(array $dataKunjunganRi): array
    {
        $nonRacikanPerKunci = [];
        $racikanPerKunci = [];
        $jumlahObatTanpaKfa = 0;
        // Lembar disaring persis seperti EresepJson::lembar() (yang bukan array dilewati), urutan dipertahankan.
        $hdrLembarList = is_array($dataKunjunganRi['eresepHdr'] ?? null) ? array_values(array_filter($dataKunjunganRi['eresepHdr'], 'is_array')) : [];
        foreach ($hdrLembarList as $urutanLembar => $hdrLembar) {
            $kunciLembar = isset($hdrLembar['resepNo']) ? 'lembar' . (int) $hdrLembar['resepNo'] : 'lembarKe' . ($urutanLembar + 1);
            // Satu lembar dibaca dengan helper yang SAMA (data berisi lembar itu saja) → hasil = potongan urutan global.
            $dataSatuLembar = ['eresepHdr' => [$hdrLembar]];
            $obatTanpaKfaLembar = 0;
            $jumlahPerKunci = [];
            foreach (E01MedicationKfa::nonRacikanList($dataSatuLembar, $obatTanpaKfaLembar) as $obat) {
                $kunciItem = self::kunciUnikStatis("{$kunciLembar}:nonRacikan:{$obat['productId']}", $jumlahPerKunci);
                $nonRacikanPerKunci[$kunciItem] = $obat;
            }
            $jumlahObatTanpaKfa += $obatTanpaKfaLembar;
            foreach (E02MedicationCompoundKfa::grupList($dataSatuLembar) as $grupRacikan) {
                $kunciItem = self::kunciUnikStatis("{$kunciLembar}:racikan:{$grupRacikan['noRacikan']}", $jumlahPerKunci);
                $racikanPerKunci[$kunciItem] = $grupRacikan;
            }
        }

        return ['nonRacikan' => $nonRacikanPerKunci, 'racikan' => $racikanPerKunci, 'obatTanpaKfa' => $jumlahObatTanpaKfa];
    }

    /** Sama dengan LangkahKirim::kunciUnik(), versi statis untuk itemPerLembar(). */
    private static function kunciUnikStatis(string $kunciDasar, array &$jumlahPerKunci): string
    {
        $jumlahPerKunci[$kunciDasar] = ($jumlahPerKunci[$kunciDasar] ?? 0) + 1;

        return $jumlahPerKunci[$kunciDasar] === 1 ? $kunciDasar : "{$kunciDasar}#{$jumlahPerKunci[$kunciDasar]}";
    }

    /**
     * Semua item resep yang siap dikirim, berkunci per lembar (itemPerLembar). Isinya: potongan payload + ringkasan
     * untuk peta dispense. Nomor item (`{riHdrNo}-{nomor}`) BUKAN posisi di daftar: item terkirim memakai nomor
     * tersimpannya, item baru mendapat $nomorBerikutnya dan seterusnya (non-racikan dulu, lalu racikan). Kunjungan
     * yang belum pernah dikirim → 1, 2, 3, … sama persis dengan penomoran kartu lama.
     *
     * @return array<string, array{payload: array, ringkas: array}>
     */
    private function itemResepPerKunci(string $noKunjungan, array $itemPerLembar, string $tanggalMasukRi, array $nomorPerKunciItem, int $nomorBerikutnya): array
    {
        $itemPerKunci = [];
        foreach ($itemPerLembar['nonRacikan'] as $kunciItem => $obat) {
            $nomorItem = $nomorPerKunciItem[$kunciItem] ?? $nomorBerikutnya++;
            $itemId = "{$noKunjungan}-{$nomorItem}";
            $itemPerKunci[$kunciItem] = [
                'payload' => E05MedicationFormTakar::bentuk($obat['takar']) + [
                    'registrationId' => $obat['code'], 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => $obat['code'], 'medicationDisplay' => $obat['display'],
                    'medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound',
                    'prescriptionItemId' => $itemId,
                    'authoredOn' => $this->sumberDataRi->tanggal((string) ($obat['resepDate'] ?? '') ?: $tanggalMasukRi,
                        "Tanggal resep {$obat['display']} (resepDate / tanggal masuk)")->toIso8601String(),
                    // Aturan pakai sebagai teks signa e-resep (tanpa menafsir ke timing terstruktur).
                    'dosageInstruction' => $obat['signa'] !== '' ? [['text' => $obat['signa']]] : [],
                    'dispenseRequest' => [], 'reasonReference' => [],
                ],
                'ringkas' => ['jenis' => 'nonRacikan', 'kunci' => $obat['productId'], 'kode' => $obat['code'], 'display' => $obat['display'], 'qty' => $obat['qty'], 'nomor' => $nomorItem],
            ];
        }

        // Racikan: campurannya tak punya kode KFA; yang ber-KFA tiap bahannya. Grup yang bahannya tak lengkap TIDAK
        // dikirim (dilaporkan pemanggil).
        foreach ($itemPerLembar['racikan'] as $kunciItem => $grupRacikan) {
            if (!$grupRacikan['siap']) {
                continue;
            }
            $nomorItem = $nomorPerKunciItem[$kunciItem] ?? $nomorBerikutnya++;
            $itemId = "{$noKunjungan}-{$nomorItem}";
            $namaRacikan = $grupRacikan['display'];
            $itemPerKunci[$kunciItem] = [
                'payload' => E05MedicationFormTakar::bentuk($grupRacikan['takar']) + E02MedicationCompoundKfa::jenis($grupRacikan) + [
                    'registrationId' => "RACIKAN-{$itemId}", 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => '', 'medicationDisplay' => $namaRacikan,
                    'ingredient' => E02MedicationCompoundKfa::fhirIngredient($grupRacikan),
                    'prescriptionItemId' => $itemId,
                    'authoredOn' => $this->sumberDataRi->tanggal((string) ($grupRacikan['resepDate'] ?? '') ?: $tanggalMasukRi,
                        "Tanggal resep {$namaRacikan} (resepDate / tanggal masuk)")->toIso8601String(),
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
     * Obat TANPA productId sengaja ikut dilaporkan sebagai baris tersendiri: obat itu TIDAK akan berangkat, dan tak
     * ada pesan galat apa pun untuknya.
     */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $obatTanpaKfa = 0;
        $pratinjauResepRiList = [];
        foreach (E01MedicationKfa::nonRacikanList($konteks->dataKunjungan, $obatTanpaKfa) as $urutanObat => $obat) {
            $pratinjauResepRiList[] = [
                'label' => 'Obat ' . ($urutanObat + 1),
                'nilai' => (string) ($obat['display'] ?? '-'),
                'ket' => 'KFA ' . ($obat['code'] ?? '-') . ' · qty ' . ($obat['qty'] ?? 1),
            ];
        }
        if ($obatTanpaKfa > 0) {
            $pratinjauResepRiList[] = [
                'label' => 'TIDAK dikirim',
                'nilai' => $obatTanpaKfa . ' obat tanpa kode KFA',
                'ket' => 'productId kosong di Master Obat — dilewati diam-diam oleh pengiriman',
            ];
        }

        return [...$pratinjauResepRiList, ...E02MedicationCompoundKfa::pratinjauList($konteks->dataKunjungan)];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('medicationRequestIds', []));
        $ringkasRacikan = E02MedicationCompoundKfa::ringkas($dataKunjunganRi);
        $obatTanpaKfa = 0;
        $jumlahSiapKirim = count(E01MedicationKfa::nonRacikanList($dataKunjunganRi, $obatTanpaKfa));

        $catatanList = [KeadaanKartu::catatan("Non-racikan: {$jumlahSiapKirim} siap kirim (" . EresepJson::jumlahLembar($dataKunjunganRi) . ' lembar).')];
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

<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationAdministration (KFA) — Playbook IGD bab 21
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.observasi.obatDanCairan.pemberianObatDanCairan[] (modul Obat & Cairan UGD;
// │               jenisPemberian DARAH bukan obat → tidak dikirim & tidak dihitung) · productId → immst_products
// │               .product_id_satusehat (KFA) · dosis & rute → C07ObservationLanjutanRi · drId → dr_uuid (performer)
// │               · satusehat.medicationRequestItems (nonRacikan, kunci = productId) → request
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter UGD, bila IHS-nya ada) · MedicationRequest (bila
// │               obat yang sama ada di resep terkirim) · Organization (manufacturer Medication contained)
// │ Urutan kirim: sesudah medication-dispense
// │ Simpan key  : satusehat.pemberianObatIds = [kunci entri => id MedicationAdministration] (lama, tetap dipakai
// │               sebagai peta id) · pemberianObatSidikPerKunci (baru, sidik isian per entri)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-pemberian-obat (2026-12-20). Payload sama
// │               (MedicationAdministrationTrait::createMedicationAdministration): identifier UGD-{rjNo}-{kunci},
// │               category inpatient, mad-1 (route hanya ikut bila dose ada). Baris tanpa productId/KFA DILEWATI
// │               tapi dihitung & dilaporkan; entri tanpa jam pemberian DILEWATI & dilaporkan (tidak diisi jam
// │               sekarang). Kunci entri = id entri (cadangan urutan-N) — sama dengan kartu lama, jadi
// │               pemberianObatIds lama sudah berupa peta per entri: entri lamanya tak dikirim ulang (hanya dicatat
// │               sidik patokannya), entri baru ikut terkirim, isi berubah → PUT ke id lama ("Kirim Update").
// │               OPSIONAL — tanpa entri ber-KFA = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationAdministrationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\C07ObservationLanjutanRi;
use App\Support\Options\CairanMasukOptions;
use Illuminate\Support\Facades\DB;

/** Obat & cairan yang diberikan di UGD: satu MedicationAdministration per entri ber-KFA. */
class PemberianObatUgd extends LangkahKirim
{
    use MedicationAdministrationTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'pemberian-obat';
    }

    public function judul(): string
    {
        return 'Pemberian Obat';
    }

    public function keterangan(): string
    {
        return 'Obat & cairan yang diberikan di UGD (KFA), opsional.';
    }

    /** Ber-sidik per entri; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['pemberianObatIds', 'pemberianObatSidikPerKunci'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $entriObatUgdList = $this->entriObat($dataKunjunganUgd);
        $entriBerKfaPerKunci = $this->denganKfa($entriObatUgdList);
        $petaIdPemberianObat = (array) $konteks->satuSehat('pemberianObatIds', []);
        $jumlahTanpaKfa = count($entriObatUgdList) - count($entriBerKfaPerKunci);
        if ($entriBerKfaPerKunci === []) {
            return match (true) {
                $petaIdPemberianObat !== [] => HasilKirim::sudahTerkirim('Semua pemberian obat ber-KFA sudah pernah dikirim.'),
                $entriObatUgdList !== [] => HasilKirim::dilewati('Pemberian obat belum punya kode KFA (pilih obat dari master ber-KFA) — dilewati.'),
                default => HasilKirim::dilewati('Belum ada pemberian obat di modul Obat & Cairan (opsional), dilewati.'),
            };
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $idOrganisasi = (string) (config('satusehat.organization_id') ?? '');
        // Dokter boleh kosong (sama dengan kartu lama): performer dihilangkan trait.
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd);
        $namaPasien = (string) ($dataKunjunganUgd['regName'] ?? '');
        $rjNo = $konteks->noKunjungan;
        // Resep non-racikan terkirim, berkunci productId → id MedicationRequest.
        $idMedicationRequestPerProduk = collect($konteks->satuSehat('medicationRequestItems', []))
            ->filter(fn($itemResep) => ($itemResep['jenis'] ?? '') === 'nonRacikan' && filled($itemResep['id'] ?? null))
            ->mapWithKeys(fn($itemResep) => [(string) ($itemResep['kunci'] ?? '') => (string) $itemResep['id']])
            ->all();

        // Item = ISIAN yang dikirim ke createMedicationAdministration(), bukan entri EMR mentah — sidik hanya
        // berubah bila yang berangkat berubah.
        $isianPemberianObatPerKunci = [];
        $entriTanpaJamList = [];
        foreach ($entriBerKfaPerKunci as $kunciEntri => $entriObat) {
            $jamPemberian = trim((string) ($entriObat['waktuPemberian'] ?? ''));
            if ($jamPemberian === '') {
                // Entri yang sudah terkirim lalu jamnya dikosongkan tak bisa diperbarui — dibiarkan, tak dilaporkan
                // (sama dengan kartu lama: entri terkirim tak pernah diperiksa lagi).
                if (!isset($petaIdPemberianObat[$kunciEntri])) {
                    $entriTanpaJamList[] = (trim((string) ($entriObat['namaObatAtauJenisCairan'] ?? '')) ?: $entriObat['_kfaName']) . ' (jam pemberian kosong — lengkapi di EMR)';
                }
                continue;
            }
            $dosis = C07ObservationLanjutanRi::dosis((string) ($entriObat['dosis'] ?? ''));
            $rute = C07ObservationLanjutanRi::rute((string) ($entriObat['rute'] ?? ''));

            $isianPemberianObat = [
                'medContainedId'    => 'medadm-' . $kunciEntri,
                'orgId'             => $idOrganisasi,
                'medicationCode'    => $entriObat['_kfaCode'],
                'medicationDisplay' => $entriObat['_kfaName'],
                'patientId'         => $ihsPasien,
                'patientName'       => $namaPasien,
                'encounterId'       => $encounterId,
                'effectiveDate'     => $this->sumberDataUgd->tanggal($jamPemberian, 'Jam pemberian obat')->toIso8601String(),
                'performerId'       => $ihsDokter,
                'identifierValue'   => 'UGD-' . $rjNo . '-' . $kunciEntri,
                'category'          => 'inpatient',
                'requestId'         => $idMedicationRequestPerProduk[trim((string) ($entriObat['productId'] ?? ''))] ?? null,
            ];
            // mad-1: route hanya ikut bila dose ada (dosage wajib punya dose/rate).
            if ($dosis !== null) {
                $isianPemberianObat['dose'] = $dosis;
                $isianPemberianObat['dosageText'] = C07ObservationLanjutanRi::teksDosis($entriObat['dosis'] ?? null, $entriObat['rute'] ?? null);
                if ($rute !== null) {
                    $isianPemberianObat['routeCode'] = $rute['code'];
                    $isianPemberianObat['routeDisplay'] = $rute['display'];
                }
            } elseif (($catatanDosis = C07ObservationLanjutanRi::catatanDosis($entriObat['dosis'] ?? null, $entriObat['rute'] ?? null)) !== null) {
                $isianPemberianObat['note'] = $catatanDosis;
            }
            $isianPemberianObatPerKunci[$kunciEntri] = $isianPemberianObat;
        }

        $pesanTanpaKfa = $jumlahTanpaKfa > 0 ? " {$jumlahTanpaKfa} baris tanpa KFA dilewati." : '';
        $pesanTanpaJam = $entriTanpaJamList !== [] ? ' Dilewati: ' . implode('; ', $entriTanpaJamList) . '.' : '';
        if ($isianPemberianObatPerKunci === []) {
            if ($entriTanpaJamList === []) {
                return HasilKirim::sudahTerkirim('Semua pemberian obat ber-KFA sudah pernah dikirim.');
            }
            throw new \DomainException('Tidak ada pemberian obat yang bisa dikirim.' . $pesanTanpaJam . $pesanTanpaKfa);
        }

        $hasilPerItem = $this->kirimPerItem($petaIdPemberianObat, $isianPemberianObatPerKunci,
            fn(array $isianPemberianObat) => (string) ($this->createMedicationAdministration($isianPemberianObat)['id'] ?? ''),
            fn(array $petaIdPemberianObat, array $sidikPerKunci) => $konteks->simpan(['pemberianObatIds' => $petaIdPemberianObat,
                'pemberianObatSidikPerKunci' => $sidikPerKunci]),
            (array) $konteks->satuSehat('pemberianObatSidikPerKunci', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id MedicationAdministration (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }
            if ($entriTanpaJamList !== []) {
                throw new \DomainException('Tidak ada pemberian obat baru yang bisa dikirim.' . $pesanTanpaJam . $pesanTanpaKfa);
            }

            return HasilKirim::sudahTerkirim('Semua pemberian obat ber-KFA sudah pernah dikirim.');
        }

        $pesanHasilKirimPemberianObat = 'Pemberian obat berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'entri') . ').' . $pesanTanpaJam . $pesanTanpaKfa;

        return $entriTanpaJamList !== [] ? HasilKirim::peringatan($pesanHasilKirimPemberianObat) : HasilKirim::sukses($pesanHasilKirimPemberianObat);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada pemberian obat di modul Obat dan Cairan UGD (opsional).';
    }

    /** Isi yang AKAN dikirim, dari sumber & penyaring yang SAMA dengan kirim(). */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $entriObatUgdList = $this->entriObat($konteks->dataKunjungan);
        $petaIdPemberianObat = (array) $konteks->satuSehat('pemberianObatIds', []);
        $entriBerKfaPerKunci = $this->denganKfa($entriObatUgdList);

        $pratinjauPemberianObatList = [];
        foreach ($entriObatUgdList as $urutanEntri => $entriObat) {
            $kunciEntri = $this->kunciEntri($entriObat, $urutanEntri);
            $pratinjauPemberianObatList[] = [
                'label' => trim((string) ($entriObat['namaObatAtauJenisCairan'] ?? '-')),
                'nilai' => trim(implode(' · ', array_filter([trim((string) ($entriObat['dosis'] ?? '')), trim((string) ($entriObat['rute'] ?? ''))]))),
                'ket'   => trim((string) ($entriObat['waktuPemberian'] ?? '')) . ' — ' . match (true) {
                    isset($petaIdPemberianObat[$kunciEntri]) => 'sudah terkirim',
                    isset($entriBerKfaPerKunci[$kunciEntri]) => 'akan dikirim (KFA ' . $entriBerKfaPerKunci[$kunciEntri]['_kfaCode'] . ')',
                    default => 'dilewati: tanpa obat master ber-KFA',
                },
            ];
        }

        return $pratinjauPemberianObatList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $entriObatUgdList = $this->entriObat($konteks->dataKunjungan);
        $jumlahTerkirim = count((array) $konteks->satuSehat('pemberianObatIds', []));
        $jumlahSiapKirim = count($this->denganKfa($entriObatUgdList));
        $jumlahTanpaKfa = count($entriObatUgdList) - $jumlahSiapKirim;
        $tuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahSiapKirim;

        $catatanList = [];
        if ($jumlahTanpaKfa > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTanpaKfa} baris tanpa KFA dilewati.", 'peringatan');
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahSiapKirim} entri terkirim", 'sukses');
        }

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Entri pemberian obat & cairan, tanpa transfusi darah (bukan obat: tidak dikirim & tidak dihitung "dilewati").
     *
     * @return list<array>
     */
    private function entriObat(array $dataKunjunganUgd): array
    {
        return array_values(array_filter(
            (array) ($dataKunjunganUgd['observasi']['obatDanCairan']['pemberianObatDanCairan'] ?? []),
            // Transfusi darah & minum/sonde bukan obat: tidak dikirim & tidak dihitung "dilewati".
            fn($entriObat) => !CairanMasukOptions::bukanObat((array) $entriObat),
        ));
    }

    /** Kunci pencatatan per entri: id entri (selalu ada sejak modul Obat & Cairan), cadangan urutan. */
    private function kunciEntri(array $entriObat, int $urutanEntri): string
    {
        return (string) (($entriObat['id'] ?? '') ?: 'urutan-' . $urutanEntri);
    }

    /**
     * Entri yang punya productId DAN produknya ber-KFA, dengan kode KFA terlampir (_kfaCode, _kfaName).
     *
     * @return array<string, array> kunci = kunciEntri()
     */
    private function denganKfa(array $entriObatUgdList): array
    {
        $productIdList = collect($entriObatUgdList)->pluck('productId')->map(fn($productId) => trim((string) $productId))->filter()->unique()->values()->all();
        if ($productIdList === []) {
            return [];
        }

        $masterObatPerProductId = DB::table('immst_products')
            ->whereIn('product_id', $productIdList)
            ->whereRaw('product_id_satusehat IS NOT NULL AND LENGTH(TRIM(product_id_satusehat)) > 0')
            ->get(['product_id', 'product_id_satusehat', 'product_name_satusehat'])
            ->keyBy('product_id');

        $entriBerKfaPerKunci = [];
        foreach ($entriObatUgdList as $urutanEntri => $entriObat) {
            $productId = trim((string) ($entriObat['productId'] ?? ''));
            if ($productId === '' || !$masterObatPerProductId->has($productId)) {
                continue;
            }
            $masterObat = $masterObatPerProductId->get($productId);
            $entriBerKfaPerKunci[$this->kunciEntri($entriObat, $urutanEntri)] = [
                ...$entriObat,
                '_kfaCode' => (string) $masterObat->product_id_satusehat,
                '_kfaName' => (string) ($masterObat->product_name_satusehat ?: ($entriObat['namaObatAtauJenisCairan'] ?? '')),
            ];
        }

        return $entriBerKfaPerKunci;
    }
}

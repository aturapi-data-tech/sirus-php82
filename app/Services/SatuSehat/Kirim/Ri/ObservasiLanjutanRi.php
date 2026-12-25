<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 5. Obat → MedicationAdministration (KFA) + 3. Klinis → Observation (terapi oksigen, output cairan)
// │               — Playbook RI bab 19 (pemberian obat) & observasi lanjutan
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.observasi:
// │               obatDanCairan.pemberianObatDanCairan[] (jenisPemberian DARAH bukan obat → tidak dikirim & tidak dihitung)
// │                 · productId → immst_products.product_id_satusehat (KFA) · dosis & rute → C07ObservationLanjutanRi
// │                 · waktu = waktuPemberian → MedicationAdministration
// │               pemakaianOksigen.pemakaianOksigenData[] → C07ObservationLanjutanRi::oksigen (laju 3151-8; alat = note),
// │                 waktu = tanggalWaktuMulai
// │               pengeluaranCairan.pengeluaranCairan[] → C07ObservationLanjutanRi::pengeluaran (urine 9187-6),
// │                 waktu = waktuPengeluaran
// │               · satusehat.medicationRequestItems (nonRacikan, kunci = productId) → MedicationAdministration.request
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (bila IHS-nya ada) · MedicationRequest (bila obat yang sama ada di
// │               resep terkirim) · Organization (manufacturer Medication contained)
// │ Urutan kirim: sesudah medication-request (memakai medicationRequestItems)
// │ Simpan key  : satusehat.observasiLanjutanIds (lama, list datar semua id — tetap ditulis, dibaca Coding Pemeriksaan RI) ·
// │               baru: observasiLanjutanIdPerKunci / observasiLanjutanSidikPerKunci (kunci item: `obat|{id entri}`,
// │               `oksigen|{tanggalWaktuMulai}|{LOINC}`, `pengeluaran|{waktuPengeluaran}|{LOINC}`)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-observasi-lanjutan (2026-12-20). Payload sama
// │               (identifier RI-{riHdrNo}-{id entri}, category inpatient, mad-1: route hanya ikut bila dose ada). Baris obat
// │               tanpa productId/KFA DILEWATI tapi dihitung & dilaporkan. Tambahan model langkah (pola PemberianObatUgd):
// │               peta per item + sidik → entri yang ditambahkan belakangan ikut terkirim, isi berubah = PUT ke id lama
// │               ("Kirim Update"). Karena kirim tak lagi sekali-jadi, baris tanpa jam DILEWATI & dilaporkan (kartu lama
// │               menahan SELURUH kiriman) — tetap tidak diisi jam sekarang. Record kartu lama (observasiLanjutanIds
// │               terisi tanpa peta) = sudah terkirim seluruhnya, tidak dikirim ulang (tak bisa dipastikan baris mana).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationAdministrationTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Options\CairanMasukOptions;
use App\Support\Terminologi\C07ObservationLanjutanRi;
use Illuminate\Support\Facades\DB;

/** Observasi lanjutan RI: pemberian obat/cairan (MedicationAdministration), oksigen & pengeluaran cairan (Observation). */
class ObservasiLanjutanRi extends LangkahKirim
{
    use ObservationTrait, MedicationAdministrationTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'observasi-lanjutan';
    }

    public function judul(): string
    {
        return 'Obat, Oksigen & Cairan';
    }

    public function keterangan(): string
    {
        return 'Pemberian obat & cairan, laju oksigen + alatnya, pengeluaran urine.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['observasiLanjutanIds', 'observasiLanjutanIdPerKunci', 'observasiLanjutanSidikPerKunci'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        if ($this->terkirimKartuLama($konteks)) {
            return HasilKirim::sudahTerkirim('Observasi lanjutan sudah pernah dikirim.');
        }

        $calonItemPerKunci = $this->calonItemPerKunci($dataKunjunganRi);
        $jumlahObatTanpaKfa = $this->jumlahObatTanpaKfa($dataKunjunganRi);
        $petaIdObservasiLanjutan = (array) $konteks->satuSehat('observasiLanjutanIdPerKunci', []);
        if ($calonItemPerKunci === []) {
            return $petaIdObservasiLanjutan !== []
                ? HasilKirim::sudahTerkirim('Observasi lanjutan sudah pernah dikirim.')
                : HasilKirim::dilewati('Tidak ada data observasi lanjutan ber-KFA (obat/cairan, oksigen, pengeluaran) untuk dikirim (opsional).'
                    . ($jumlahObatTanpaKfa > 0 ? " {$jumlahObatTanpaKfa} baris obat dilewati (tanpa productId/KFA)." : ''));
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $idOrganisasi = (string) (config('satusehat.organization_id') ?? '');
        // Kartu lama: dr_uuid DPJP, boleh kosong (performer dihilangkan builder).
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        $namaPasien = (string) ($dataKunjunganRi['regName'] ?? '');
        $riHdrNo = $konteks->noKunjungan;
        // Resep non-racikan terkirim, berkunci productId → id MedicationRequest (tautan request MA).
        $idMedicationRequestPerProduk = collect($konteks->satuSehat('medicationRequestItems', []))
            ->filter(fn($itemResep) => ($itemResep['jenis'] ?? '') === 'nonRacikan' && filled($itemResep['id'] ?? null))
            ->mapWithKeys(fn($itemResep) => [(string) ($itemResep['kunci'] ?? '') => (string) $itemResep['id']])
            ->all();

        // Item = ISIAN yang dikirim ke builder, bukan entri EMR mentah — sidik hanya berubah bila yang berangkat berubah.
        $isianPerKunci = [];
        $barisTanpaJamList = [];
        foreach ($calonItemPerKunci as $kunciItem => $calonItem) {
            if ($calonItem['waktu'] === '') {
                // Item yang sudah terkirim lalu jamnya dikosongkan tak bisa diperbarui — dibiarkan, tak dilaporkan.
                if (!isset($petaIdObservasiLanjutan[$kunciItem])) {
                    $barisTanpaJamList[$calonItem['nama']] = $calonItem['nama'] . ' (jam kosong — lengkapi di EMR)';
                }
                continue;
            }
            $waktuIso = $this->sumberDataRi->tanggal($calonItem['waktu'], $calonItem['namaWaktu'])->toIso8601String();
            if ($calonItem['jenis'] === 'obat') {
                $entriObat = $calonItem['entri'];
                $penandaEntri = $entriObat['id'] ?? $calonItem['urutanKfa'];
                $dosis = C07ObservationLanjutanRi::dosis((string) ($entriObat['dosis'] ?? ''));
                $rute = C07ObservationLanjutanRi::rute((string) ($entriObat['rute'] ?? ''));
                $isianPemberianObat = [
                    'medContainedId'    => 'medadm-' . $penandaEntri,
                    'orgId'             => $idOrganisasi,
                    'medicationCode'    => $entriObat['_kfaCode'],
                    'medicationDisplay' => $entriObat['_kfaName'],
                    'patientId'         => $ihsPasien,
                    'patientName'       => $namaPasien,
                    'encounterId'       => $encounterId,
                    'effectiveDate'     => $waktuIso,
                    'performerId'       => $ihsDpjp,
                    // Playbook RI 19 (alur apikesehatan.com): identifier resmi, kategori, tautan resep.
                    'identifierValue'   => 'RI-' . $riHdrNo . '-' . $penandaEntri,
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
                $isianPerKunci[$kunciItem] = ['jenis' => 'obat', 'isian' => $isianPemberianObat];
                continue;
            }
            $isianPerKunci[$kunciItem] = ['jenis' => 'observation', 'isian' => array_merge([
                'patientId'     => $ihsPasien,
                'encounterId'   => $encounterId,
                'performerId'   => $ihsDpjp,
                'effectiveDate' => $waktuIso,
            ], $calonItem['observation'])];
        }

        $pesanTanpaKfa = $jumlahObatTanpaKfa > 0 ? " {$jumlahObatTanpaKfa} baris obat dilewati (tanpa productId/KFA)." : '';
        $pesanTanpaJam = $barisTanpaJamList !== [] ? ' Dilewati: ' . implode('; ', $barisTanpaJamList) . '.' : '';
        if ($isianPerKunci === []) {
            if ($barisTanpaJamList === []) {
                return HasilKirim::sudahTerkirim('Observasi lanjutan sudah pernah dikirim.');
            }
            throw new \DomainException('Observasi lanjutan belum bisa dikirim: ' . count($barisTanpaJamList) . ' baris (obat/cairan, oksigen, pengeluaran) jamnya kosong — lengkapi di EMR dulu.' . $pesanTanpaJam . $pesanTanpaKfa);
        }

        $hasilPerItem = $this->kirimPerItem($petaIdObservasiLanjutan, $isianPerKunci,
            fn(array $isianItem) => (string) (($isianItem['jenis'] === 'obat'
                ? $this->createMedicationAdministration($isianItem['isian'])
                : $this->createObservation($isianItem['isian']))['id'] ?? ''),
            fn(array $petaIdObservasiLanjutan, array $sidikPerKunci) => $konteks->simpan([
                'observasiLanjutanIds' => array_values($petaIdObservasiLanjutan),
                'observasiLanjutanIdPerKunci' => $petaIdObservasiLanjutan,
                'observasiLanjutanSidikPerKunci' => $sidikPerKunci,
            ]),
            (array) $konteks->satuSehat('observasiLanjutanSidikPerKunci', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('Tidak ada nilai observasi lanjutan valid untuk dikirim — SATUSEHAT tidak mengembalikan id ('
                    . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }
            if ($barisTanpaJamList !== []) {
                throw new \DomainException('Tidak ada observasi lanjutan baru yang bisa dikirim.' . $pesanTanpaJam . $pesanTanpaKfa);
            }

            return HasilKirim::sudahTerkirim('Observasi lanjutan sudah pernah dikirim.');
        }

        $pesanHasilKirim = 'Observasi lanjutan berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'resource') . ').' . $pesanTanpaJam . $pesanTanpaKfa;

        return $barisTanpaJamList !== [] ? HasilKirim::peringatan($pesanHasilKirim) : HasilKirim::sukses($pesanHasilKirim);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada entri observasi lanjutan (obat/cairan, oksigen, pengeluaran) di EMR RI.';
    }

    /** Entri yang AKAN dikirim, dari sumber yang SAMA dengan kirim(); tiga jenis ditampilkan terpisah. */
    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $pratinjauObservasiLanjutanList = [];
        foreach ($this->entriObat($dataKunjunganRi) as $urutanEntri => $entriObat) {
            $pratinjauObservasiLanjutanList[] = [
                'label' => 'Obat/cairan ' . ($urutanEntri + 1),
                'nilai' => trim((string) ($entriObat['namaObatAtauJenisCairan'] ?? '-')),
                'ket' => trim(implode(' · ', array_filter([
                    trim((string) ($entriObat['dosis'] ?? '')),
                    trim((string) ($entriObat['rute'] ?? '')),
                    trim((string) ($entriObat['waktuPemberian'] ?? '')),
                ]))),
            ];
        }
        foreach ($this->entriOksigen($dataKunjunganRi) as $urutanEntri => $entriOksigen) {
            $pratinjauObservasiLanjutanList[] = [
                'label' => 'Oksigen ' . ($urutanEntri + 1),
                'nilai' => trim(trim((string) ($entriOksigen['jenisAlatOksigen'] ?? '-')) . ' ' . trim((string) ($entriOksigen['dosisOksigen'] ?? ''))),
                'ket' => trim((string) ($entriOksigen['tanggalWaktuMulai'] ?? '')),
            ];
        }
        foreach ($this->entriPengeluaran($dataKunjunganRi) as $urutanEntri => $entriPengeluaran) {
            $pratinjauObservasiLanjutanList[] = [
                'label' => 'Pengeluaran cairan ' . ($urutanEntri + 1),
                'nilai' => trim(trim((string) ($entriPengeluaran['jenisOutput'] ?? '-')) . ' ' . trim((string) ($entriPengeluaran['volume'] ?? ''))),
                'ket' => trim((string) ($entriPengeluaran['waktuPengeluaran'] ?? '')),
            ];
        }

        return $pratinjauObservasiLanjutanList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $jumlahTerkirim = count((array) $konteks->satuSehat('observasiLanjutanIds', []));
        $jumlahObatTanpaKfa = $this->jumlahObatTanpaKfa($dataKunjunganRi);
        $jumlahObatSiap = count($this->denganKfa($this->entriObat($dataKunjunganRi)));
        $jumlahOksigen = count($this->entriOksigen($dataKunjunganRi));
        $jumlahPengeluaran = count($this->entriPengeluaran($dataKunjunganRi));
        // Kartu lama: terkirim = sekali kirim. Peta per item: tuntas bila tak ada item ber-jam yang belum di peta.
        $jumlahBelumDikirim = $this->terkirimKartuLama($konteks) ? 0 : count(array_diff_key(
            array_filter($this->calonItemPerKunci($dataKunjunganRi), fn($calonItem) => $calonItem['waktu'] !== ''),
            (array) $konteks->satuSehat('observasiLanjutanIdPerKunci', [])));
        $tuntas = $jumlahTerkirim > 0 && $jumlahBelumDikirim === 0;

        $catatanList = [];
        if ($jumlahObatSiap > 0 || $jumlahOksigen > 0 || $jumlahPengeluaran > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahObatSiap} obat, {$jumlahOksigen} oksigen, {$jumlahPengeluaran} pengeluaran.", 'biasa');
        }
        if ($jumlahObatTanpaKfa > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahObatTanpaKfa} baris obat tanpa KFA dilewati.", 'peringatan');
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
            if ($jumlahBelumDikirim > 0) {
                $catatanList[] = KeadaanKartu::catatan("{$jumlahBelumDikirim} item belum dikirim.", 'peringatan');
            }
        }

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /** Kartu lama mengirim sekali jadi (observasiLanjutanIds terisi) tanpa peta per item. */
    private function terkirimKartuLama(KonteksKirim $konteks): bool
    {
        return !empty($konteks->satuSehat('observasiLanjutanIds')) && empty($konteks->satuSehat('observasiLanjutanIdPerKunci'));
    }

    /**
     * Semua item yang seharusnya terkirim, urut seperti kartu lama (obat → oksigen → pengeluaran), berkunci stabil.
     *
     * @return array<string, array{jenis: string, nama: string, waktu: string, namaWaktu: string, entri?: array, urutanKfa?: int, observation?: array}>
     */
    private function calonItemPerKunci(array $dataKunjunganRi): array
    {
        $calonItemPerKunci = [];
        $jumlahPerKunci = [];
        foreach ($this->denganKfa($this->entriObat($dataKunjunganRi)) as $urutanKfa => $entriObat) {
            $kunciItem = $this->kunciUnik('obat|' . ($entriObat['id'] ?? $urutanKfa), $jumlahPerKunci);
            $calonItemPerKunci[$kunciItem] = [
                'jenis' => 'obat',
                'nama' => trim((string) ($entriObat['namaObatAtauJenisCairan'] ?? '')) ?: $entriObat['_kfaName'],
                'waktu' => trim((string) ($entriObat['waktuPemberian'] ?? '')),
                'namaWaktu' => 'Jam pemberian obat',
                'entri' => $entriObat,
                'urutanKfa' => $urutanKfa,
            ];
        }
        foreach ([
            ['oksigen', $this->entriOksigen($dataKunjunganRi), 'tanggalWaktuMulai', 'Waktu mulai oksigen', 'Oksigen'],
            ['pengeluaran', $this->entriPengeluaran($dataKunjunganRi), 'waktuPengeluaran', 'Waktu pengeluaran cairan', 'Pengeluaran cairan'],
        ] as [$jenisObservasi, $entriObservasiList, $keyWaktu, $namaWaktu, $labelJenis]) {
            foreach (array_values($entriObservasiList) as $urutanEntri => $entriObservasi) {
                $observationList = $jenisObservasi === 'oksigen'
                    ? C07ObservationLanjutanRi::oksigen((array) $entriObservasi)
                    : C07ObservationLanjutanRi::pengeluaran((array) $entriObservasi);
                $waktuEntri = trim((string) ($entriObservasi[$keyWaktu] ?? ''));
                foreach ($observationList as $observation) {
                    $kunciItem = $this->kunciUnik($jenisObservasi . '|' . ($waktuEntri ?: 'urutan-' . $urutanEntri) . '|' . $observation['code']['code'], $jumlahPerKunci);
                    $calonItemPerKunci[$kunciItem] = [
                        'jenis' => $jenisObservasi,
                        'nama' => $labelJenis . ' ' . ($urutanEntri + 1),
                        'waktu' => $waktuEntri,
                        'namaWaktu' => $namaWaktu,
                        'observation' => $observation,
                    ];
                }
            }
        }

        return $calonItemPerKunci;
    }

    /** @return list<array> pemberian obat & cairan tanpa transfusi darah (bukan obat: tidak dikirim & tidak dihitung "dilewati") */
    private function entriObat(array $dataKunjunganRi): array
    {
        return array_values(array_filter(
            (array) ($dataKunjunganRi['observasi']['obatDanCairan']['pemberianObatDanCairan'] ?? []),
            // Transfusi darah & minum/sonde bukan obat: tidak dikirim & tidak dihitung "dilewati".
            fn($entriObat) => !CairanMasukOptions::bukanObat((array) $entriObat),
        ));
    }

    /** @return array<int, array> */
    private function entriOksigen(array $dataKunjunganRi): array
    {
        return (array) ($dataKunjunganRi['observasi']['pemakaianOksigen']['pemakaianOksigenData'] ?? []);
    }

    /** @return array<int, array> */
    private function entriPengeluaran(array $dataKunjunganRi): array
    {
        return (array) ($dataKunjunganRi['observasi']['pengeluaranCairan']['pengeluaranCairan'] ?? []);
    }

    private function jumlahObatTanpaKfa(array $dataKunjunganRi): int
    {
        $entriObatList = $this->entriObat($dataKunjunganRi);

        return count($entriObatList) - count($this->denganKfa($entriObatList));
    }

    /**
     * Sisakan hanya baris yang punya productId DAN produknya ber-KFA, lalu lampirkan kode KFA (_kfaCode, _kfaName).
     * Urutan hasil = urutan kartu lama (indeksnya dipakai identifier entri tanpa id).
     *
     * @return list<array>
     */
    private function denganKfa(array $entriObatList): array
    {
        $productIdList = collect($entriObatList)->pluck('productId')->map(fn($productId) => trim((string) $productId))->filter()->unique()->values()->all();
        if ($productIdList === []) {
            return [];
        }

        $masterObatPerProductId = DB::table('immst_products')
            ->whereIn('product_id', $productIdList)
            ->whereRaw('product_id_satusehat IS NOT NULL AND LENGTH(TRIM(product_id_satusehat)) > 0')
            ->get(['product_id', 'product_id_satusehat', 'product_name_satusehat'])
            ->keyBy('product_id');

        $entriBerKfaList = [];
        foreach ($entriObatList as $entriObat) {
            $productId = trim((string) ($entriObat['productId'] ?? ''));
            if ($productId === '' || !$masterObatPerProductId->has($productId)) {
                continue;
            }
            $masterObat = $masterObatPerProductId->get($productId);
            $entriBerKfaList[] = [
                ...$entriObat,
                '_kfaCode' => (string) $masterObat->product_id_satusehat,
                '_kfaName' => (string) ($masterObat->product_name_satusehat ?: ($entriObat['namaObatAtauJenisCairan'] ?? '')),
            ];
        }

        return $entriBerKfaList;
    }
}

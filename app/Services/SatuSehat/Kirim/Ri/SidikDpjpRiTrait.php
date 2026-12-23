<?php

namespace App\Services\SatuSehat\Kirim\Ri;

use App\Services\SatuSehat\Kirim\KonteksKirim;

/**
 * DPJP & rawat gabung RI di Encounter.participant — keputusan user 2026-12-23.
 *
 * Sumber: EMR RI → Pengkajian Awal → Leveling Dokter (`pengkajianAwalPasienRawatInap.levelingDokter[]`, diisi perawat,
 * bisa berjam-jam sesudah pasien masuk). `drId` kunjungan = dokter yang MERUJUK ke rawat inap — hanya dipakai sementara
 * selama Leveling Dokter belum berisi DPJP Utama.
 *
 * participant dibangun ULANG UTUH dari Leveling Dokter (seperti riwayat kamar), supaya entri yang dihapus/dikoreksi ikut
 * hilang (pola ganti DPJP simulator, EncounterResource::gantiDpjp):
 *   - Utama (urut tglEntry) → ATND. Utama pertama MENGGANTIKAN dokter perujuk sejak awal rawat; Utama berikutnya =
 *     ganti DPJP: ATND sebelumnya ditutup (period.end) di tglEntry Utama baru.
 *   - RawatGabung → SPRF (secondary performer) mulai tglEntry; DPJP Utama tidak ditutup.
 * Dikirim lewat Kirim manual saja (kartu kuning), tanpa pemicu Redis baru. Diterima staging 23/12/2026.
 */
trait SidikDpjpRiTrait
{
    private const PERAN_PESERTA_RI = ['ATND' => 'attender', 'SPRF' => 'secondary performer'];

    /**
     * participant Encounter RI dari Leveling Dokter. Dokter tanpa IHS dilewati (dicatat di $dokterTanpaIhsList).
     *
     * @return array{pesertaList: list<array>, dokterTanpaIhsList: list<string>}
     */
    protected function pesertaEncounterRi(array $dataKunjunganRi, string $mulaiRawatIso): array
    {
        $levelingDokterList = array_values(array_filter((array) ($dataKunjunganRi['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? []),
            fn($levelingDokter) => is_array($levelingDokter) && trim((string) ($levelingDokter['drId'] ?? '')) !== ''));
        $mulaiLeveling = function (array $levelingDokter) use ($mulaiRawatIso): string {
            $teksTglEntry = trim((string) ($levelingDokter['tglEntry'] ?? ''));
            if ($teksTglEntry === '') {
                return $mulaiRawatIso;
            }
            try {
                return $this->waktuTerakhir($mulaiRawatIso, $this->sumberDataRi->tanggal($teksTglEntry, 'Tanggal entri Leveling Dokter')->toIso8601String());
            } catch (\DomainException) {
                return $mulaiRawatIso;
            }
        };

        $dokterTanpaIhsList = [];
        $dpjpUtamaList = [];
        $dokterRawatGabungList = [];
        foreach ($levelingDokterList as $levelingDokter) {
            $ihsDokterLeveling = $this->sumberDataRi->ihsDokter(['drId' => (string) $levelingDokter['drId']]);
            $namaDokterLeveling = (string) ($levelingDokter['drName'] ?? $levelingDokter['drId']);
            if ($ihsDokterLeveling === '') {
                $dokterTanpaIhsList[] = $namaDokterLeveling;
                continue;
            }
            $dokterLeveling = ['ihs' => $ihsDokterLeveling, 'nama' => $namaDokterLeveling, 'mulai' => $mulaiLeveling($levelingDokter)];
            if (strcasecmp((string) ($levelingDokter['levelDokter'] ?? ''), 'Utama') === 0) {
                $dpjpUtamaList[] = $dokterLeveling;
            } elseif (!in_array($ihsDokterLeveling, array_column($dokterRawatGabungList, 'ihs'), true)) {
                $dokterRawatGabungList[] = $dokterLeveling;
            }
        }
        usort($dpjpUtamaList, fn($dpjpPertama, $dpjpKedua) => strcmp($dpjpPertama['mulai'], $dpjpKedua['mulai']));

        // Belum ada DPJP Utama → dokter perujuk (drId) sementara, seperti sebelum fitur ini.
        if ($dpjpUtamaList === []) {
            $ihsDokterPerujuk = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
            if ($ihsDokterPerujuk !== '') {
                $dpjpUtamaList[] = ['ihs' => $ihsDokterPerujuk, 'nama' => (string) ($dataKunjunganRi['drDesc'] ?? ''), 'mulai' => $mulaiRawatIso];
            }
        }

        $pesertaList = [];
        foreach ($dpjpUtamaList as $urutanDpjp => $dpjpUtama) {
            $periodeDpjp = ['start' => $urutanDpjp === 0 ? $mulaiRawatIso : $dpjpUtama['mulai']];
            if (isset($dpjpUtamaList[$urutanDpjp + 1])) {
                $periodeDpjp['end'] = $this->waktuTerakhir($periodeDpjp['start'], $dpjpUtamaList[$urutanDpjp + 1]['mulai']);
            }
            $pesertaList[] = $this->pesertaRi('ATND', $dpjpUtama, $periodeDpjp);
        }
        foreach ($dokterRawatGabungList as $dokterRawatGabung) {
            $pesertaList[] = $this->pesertaRi('SPRF', $dokterRawatGabung, ['start' => $dokterRawatGabung['mulai']]);
        }

        return ['pesertaList' => $pesertaList, 'dokterTanpaIhsList' => $dokterTanpaIhsList];
    }

    /** IHS dokter untuk POST Encounter RI pertama: DPJP Utama pertama, belum ada → dokter perujuk. */
    protected function ihsDpjpAwalRi(array $dataKunjunganRi, string $mulaiRawatIso): array
    {
        $pesertaPertama = $this->pesertaEncounterRi($dataKunjunganRi, $mulaiRawatIso)['pesertaList'][0] ?? null;

        return $pesertaPertama === null ? ['ihs' => '', 'nama' => '']
            : ['ihs' => substr((string) $pesertaPertama['individual']['reference'], strlen('Practitioner/')), 'nama' => (string) $pesertaPertama['individual']['display']];
    }

    /**
     * Encounter RI sudah terkirim: samakan participant dengan Leveling Dokter.
     *
     * @param bool $baruDibuat Encounter dibuat di kiriman ini → participant boleh dilengkapi tanpa tombol manual
     * @return array{dikirim: bool, pesan: string}|null null = tidak ada yang perlu dikirim
     */
    protected function perbaruiDpjpRi(KonteksKirim $konteks, string $encounterId, bool $baruDibuat): ?array
    {
        $mulaiRawatIso = $this->sumberDataRi->tanggal((string) ($konteks->dataKunjungan['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
        ['pesertaList' => $pesertaList, 'dokterTanpaIhsList' => $dokterTanpaIhsList] = $this->pesertaEncounterRi($konteks->dataKunjungan, $mulaiRawatIso);
        if ($pesertaList === []) {
            return null;
        }
        $catatanTanpaIhs = $dokterTanpaIhsList === [] ? '' : ' Dokter belum ber-IHS (dilewati): ' . implode(', ', $dokterTanpaIhsList) . '.';
        $sidikPesertaSekarang = $this->sidik($pesertaList);
        $sidikPesertaTerkirim = (string) $konteks->satuSehat('encounterDpjpSidik', '');
        if ($sidikPesertaTerkirim === $sidikPesertaSekarang) {
            return null;
        }
        // Yang dikirim POST: satu ATND — DPJP awal (kiriman ini) atau dokter perujuk (Encounter sebelum fitur ini).
        $pesertaSamaDenganPost = count($pesertaList) === 1 && $pesertaList[0]['type'][0]['coding'][0]['code'] === 'ATND'
            && ($baruDibuat || $pesertaList[0]['individual']['reference'] === 'Practitioner/' . $this->sumberDataRi->ihsDokter($konteks->dataKunjungan));
        if ($sidikPesertaTerkirim === '' && ($pesertaSamaDenganPost || (bool) $konteks->satuSehat('encounterFinished'))) {
            // Sama dengan yang dikirim POST / data finished sebelum fitur ini → patokan, tanpa PUT.
            if (!$this->modePeriksaPerubahan) {
                $konteks->simpan(['encounterDpjpSidik' => $sidikPesertaSekarang]);
            }

            return null;
        }
        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan(0, 1);
        }
        $teksDpjp = $this->teksPesertaRi($pesertaList);
        if (!$konteks->kirimManual && !$baruDibuat) {
            return ['dikirim' => false, 'pesan' => "DPJP/rawat gabung di Leveling Dokter berubah ({$teksDpjp}) — dikirim lewat tombol Kirim (manual).{$catatanTanpaIhs}"];
        }

        $encounterRi = $this->getEncounter($encounterId);
        unset($encounterRi['meta']);
        $encounterRi['participant'] = $pesertaList;
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterRi);
        $konteks->simpan(['encounterDpjpSidik' => $sidikPesertaSekarang]);

        return ['dikirim' => true, 'pesan' => "DPJP/rawat gabung dikirim: {$teksDpjp}.{$catatanTanpaIhs}"];
    }

    /** "DPJP: A → B · rawat gabung: C" untuk pesan & pratinjau. */
    protected function teksPesertaRi(array $pesertaList): string
    {
        $namaPerPeran = ['ATND' => [], 'SPRF' => []];
        foreach ($pesertaList as $pesertaEncounter) {
            $namaPerPeran[$pesertaEncounter['type'][0]['coding'][0]['code']][] = (string) $pesertaEncounter['individual']['display'];
        }

        return 'DPJP: ' . (implode(' → ', $namaPerPeran['ATND']) ?: '-') . ($namaPerPeran['SPRF'] !== [] ? ' · rawat gabung: ' . implode(', ', $namaPerPeran['SPRF']) : '');
    }

    private function pesertaRi(string $kodePeran, array $dokterLeveling, array $periodePeserta): array
    {
        return [
            'type' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-ParticipationType', 'code' => $kodePeran, 'display' => self::PERAN_PESERTA_RI[$kodePeran]]]]],
            'individual' => ['reference' => "Practitioner/{$dokterLeveling['ihs']}", 'display' => $dokterLeveling['nama']],
            'period' => $periodePeserta,
        ];
    }
}

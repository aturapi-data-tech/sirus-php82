<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → ClinicalImpression (asesmen "A" pada CPPT, summary = ringkasan SOAP)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.cppt[] (multi-entri, cpptId UUID stabil; soap.subjective/objective/assessment/plan,
// │               profession, tglCPPT → effective & date, cadangan entryDate)
// │ Menunjuk ke : Patient · Encounter RI · Practitioner (assessor = DPJP untuk semua entri — PPA lain sebagian belum ber-IHS)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.cpptClinicalImpressionIds = {cpptId: id} · cpptSidikPerItem
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-cppt (2026-12-20), payload sama. CPPT tak ada di playbook
// │               (rancangan SIRUS sendiri). Tambahan model langkah: kirimPerItem + sidik (`cpptSidikPerItem`) → entri yang
// │               diedit sesudah terkirim = PUT ke id lama ("Kirim Update"); entri terkirim sebelum sidik ada = patokan, tak
// │               di-PUT. Entri tanpa cpptId / SOAP kosong dilewati (sama kartu lama); entri bertanggal kosong/tak terbaca
// │               dilewati + dilaporkan (kartu lama berhenti di entri itu). Entri yang dihapus di EMR dibiarkan di SATUSEHAT.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** CPPT RI: tiap entri ber-SOAP jadi satu ClinicalImpression. Hanya entri baru / berubah yang dikirim. */
class CpptRi extends LangkahKirim
{
    use ClinicalImpressionTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'cppt';
    }

    public function judul(): string
    {
        return 'CPPT (Clinical Impression)';
    }

    public function keterangan(): string
    {
        return 'Catatan perkembangan SOAP. Assessor = DPJP.';
    }

    public function keyMilik(): array
    {
        return ['cpptClinicalImpressionIds', 'cpptSidikPerItem'];
    }

    /** Ber-sidik lewat kirimPerItem; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Assessor = DPJP (cadangan MVP untuk semua entri CPPT).
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi) ?: throw new \DomainException('IHS DPJP (dr_uuid) kosong — lengkapi di master dokter.');

        $entriCpptList = (array) ($dataKunjunganRi['cppt'] ?? []);
        if ($entriCpptList === []) {
            throw new \DomainException('Belum ada CPPT untuk dikirim.');
        }

        // Kunci item = cpptId (sama dengan peta kartu lama). Isi item = isian yang dikirim ke builder (bahan sidik).
        $clinicalImpressionPerCpptId = [];
        $entriTanpaTanggalList = [];
        foreach ($entriCpptList as $entriCppt) {
            $cpptId = (string) ($entriCppt['cpptId'] ?? '');
            $ringkasanSoap = $this->ringkasanSoap((array) ($entriCppt['soap'] ?? []));
            if ($cpptId === '' || $ringkasanSoap === '') {
                continue; // tanpa id stabil / tak ada isi SOAP
            }
            try {
                $tanggalCppt = $this->sumberDataRi->tanggal((string) ($entriCppt['tglCPPT'] ?? ($dataKunjunganRi['entryDate'] ?? '')), 'Tanggal CPPT');
            } catch (\DomainException) {
                $entriTanpaTanggalList[] = trim((string) ($entriCppt['profession'] ?? '')) ?: $cpptId;
                continue;
            }
            $profesi = trim((string) ($entriCppt['profession'] ?? ''));
            $clinicalImpressionPerCpptId[$cpptId] = [
                'patientId'   => $ihsPasien,
                'encounterId' => $encounterId,
                'assessorId'  => $ihsDpjp,
                'summary'     => $ringkasanSoap,
                'description' => trim('CPPT ' . $profesi . ' — ' . (string) ($entriCppt['tglCPPT'] ?? '')),
                'effective'   => $tanggalCppt->toIso8601String(),
                'date'        => $tanggalCppt->toIso8601String(),
            ];
        }
        $pesanTanpaTanggal = $entriTanpaTanggalList === [] ? ''
            : ' ' . count($entriTanpaTanggalList) . ' entri dilewati — tanggal CPPT kosong/tak terbaca (' . implode(', ', $entriTanpaTanggalList) . ').';

        $hasilPerItem = $this->kirimPerItem((array) $konteks->satuSehat('cpptClinicalImpressionIds', []), $clinicalImpressionPerCpptId,
            fn(array $clinicalImpression) => (string) ($this->createClinicalImpression($clinicalImpression)['id'] ?? ''),
            fn(array $petaIdClinicalImpression, array $sidikPerKunci) => $konteks->simpan([
                'cpptClinicalImpressionIds' => $petaIdClinicalImpression, 'cpptSidikPerItem' => $sidikPerKunci]),
            (array) $konteks->satuSehat('cpptSidikPerItem', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id ClinicalImpression.');
            }
            if ($clinicalImpressionPerCpptId === [] && $entriTanpaTanggalList !== []) {
                throw new \DomainException('Tidak ada entri CPPT yang bisa dikirim.' . $pesanTanpaTanggal);
            }

            return HasilKirim::sudahTerkirim('Tidak ada CPPT baru untuk dikirim (semua sudah terkirim).' . $pesanTanpaTanggal);
        }

        $pesanHasil = 'CPPT berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'entri') . ').' . $pesanTanpaTanggal;

        return $entriTanpaTanggalList !== [] ? HasilKirim::peringatan($pesanHasil) : HasilKirim::sukses($pesanHasil);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada entri CPPT — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauCpptList = [];
        foreach (array_values((array) ($konteks->dataKunjungan['cppt'] ?? [])) as $urutanCppt => $entriCppt) {
            $pratinjauCpptList[] = [
                'label' => 'CPPT ' . ($urutanCppt + 1),
                'nilai' => trim((string) ($entriCppt['profession'] ?? '')) ?: '(profesi kosong)',
                'ket' => trim((string) ($entriCppt['tglCPPT'] ?? '')),
            ];
        }

        return $pratinjauCpptList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('cpptClinicalImpressionIds', []));
        $jumlahEntri = count((array) ($konteks->dataKunjungan['cppt'] ?? []));
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahEntri;

        $catatanList = [];
        if ($jumlahEntri > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahEntri} entri terkirim.");
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
        }

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    /** Ringkas SOAP jadi satu teks summary ("S: …\nO: …"). */
    private function ringkasanSoap(array $soap): string
    {
        $bagianSoapList = [];
        foreach (['subjective' => 'S', 'objective' => 'O', 'assessment' => 'A', 'plan' => 'P'] as $keySoap => $labelSoap) {
            $isiSoap = trim((string) ($soap[$keySoap] ?? ''));
            if ($isiSoap !== '') {
                $bagianSoapList[] = "{$labelSoap}: {$isiSoap}";
            }
        }

        return implode("\n", $bagianSoapList);
    }
}

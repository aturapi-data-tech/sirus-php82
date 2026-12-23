<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (survey, LOINC 8693-4 Mental status + value SNOMED)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.anamnesa.statusPsikologis (toggle EMR) → C04ObservationStatusPsikologis::aktif():
// │               satu Observation per status dicentang; catatan dari sebutstatusPsikologis. OPSIONAL.
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima (cadangan dokter UGD))
// │ Urutan kirim: sesudah nyeri-kesadaran
// │ Simpan key  : satusehat.statusPsikologisIds = [kunci status => id]
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-status-psikologis (2026-12-20), logika sama:
// │               waktu = rj_date, status yang sudah terkirim dilewati, yang gagal dilaporkan tanpa menghanguskan
// │               yang berhasil. Tanpa sidik (sama dengan StatusPsikologisRj) → tak ada "Kirim Update".
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\C04ObservationStatusPsikologis;

/**
 * Pemeriksaan Fungsional — Status Psikologis (Playbook IGD bab 8a). Status yang sudah terkirim dilewati;
 * yang gagal dilaporkan tanpa menghanguskan yang berhasil.
 */
class StatusPsikologisUgd extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'status-psikologis';
    }

    public function judul(): string
    {
        return 'Status Psikologis';
    }

    public function keterangan(): string
    {
        return 'Pemeriksaan fungsional — status psikologis (SNOMED CT), opsional.';
    }

    /** Ber-sidik per item (kirimPerItem): isi berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['statusPsikologisIds', 'statusPsikologisSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $statusPsikologis = $dataKunjunganUgd['anamnesa']['statusPsikologis'] ?? [];
        $statusAktif = C04ObservationStatusPsikologis::aktif($statusPsikologis);
        $statusTerkirim = (array) $konteks->satuSehat('statusPsikologisIds', []);
        if ($statusAktif === []) {
            return HasilKirim::dilewati('Status psikologis belum dicentang di anamnesa (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawatPenerima = $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjunganUgd);
        $waktuPemeriksaan = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();
        $catatanStatusPsikologis = trim((string) ($statusPsikologis['sebutstatusPsikologis'] ?? ''));

        // Per item, ber-sidik (kirimPerItem): item baru → POST, isi berubah → PUT ke id yang sama, sama → dilewati.
        $payloadStatusPsikologisPerKunci = [];
        foreach ($statusAktif as $kunciStatus => $petaStatusPsikologis) {
            $payloadStatusPsikologisPerKunci[(string) $kunciStatus] = [
                'patientId'     => $ihsPasien,
                'encounterId'   => $encounterId,
                'performerId'   => $ihsPerawatPenerima,
                'effectiveDate' => $waktuPemeriksaan,
                'category'      => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'survey', 'display' => 'Survey']]]],
                'code'          => C04ObservationStatusPsikologis::CODE,
                'valueCodeableConcept' => ['system' => 'http://snomed.info/sct', 'code' => $petaStatusPsikologis['code'], 'display' => $petaStatusPsikologis['display'],
                    'text' => $petaStatusPsikologis['label'] . ($catatanStatusPsikologis !== '' ? ' — ' . $catatanStatusPsikologis : '')],
            ];
        }
        $hasilKirimStatusPsikologis = $this->kirimPerItem($statusTerkirim, $payloadStatusPsikologisPerKunci,
            fn(array $payloadStatusPsikologis) => (string) ($this->createObservation($payloadStatusPsikologis)['id'] ?? ''),
            fn(array $idStatusPsikologisPerKunci, array $sidikStatusPsikologisPerKunci) => $konteks->simpan(['statusPsikologisIds' => $idStatusPsikologisPerKunci, 'statusPsikologisSidik' => $sidikStatusPsikologisPerKunci]),
            (array) $konteks->satuSehat('statusPsikologisSidik', []));

        return $this->hasilKirimBanyakItem($hasilKirimStatusPsikologis, 'Status psikologis', 'status');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Status psikologis belum dicentang di anamnesa EMR (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $statusTerkirim = (array) $konteks->satuSehat('statusPsikologisIds', []);
        $pratinjauStatusPsikologisList = [];
        foreach (C04ObservationStatusPsikologis::aktif($konteks->dataKunjungan['anamnesa']['statusPsikologis'] ?? []) as $kunciStatus => $petaStatusPsikologis) {
            $pratinjauStatusPsikologisList[] = [
                'label' => $petaStatusPsikologis['label'],
                'nilai' => 'SNOMED ' . $petaStatusPsikologis['code'],
                'ket' => $petaStatusPsikologis['display'] . (isset($statusTerkirim[$kunciStatus]) ? ' — sudah terkirim' : ' — akan dikirim'),
            ];
        }

        return $pratinjauStatusPsikologisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('statusPsikologisIds', []));
        $jumlahTarget = count(C04ObservationStatusPsikologis::aktif($konteks->dataKunjungan['anamnesa']['statusPsikologis'] ?? []));
        $jumlahTuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $jumlahTuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')] : [],
        );
    }
}

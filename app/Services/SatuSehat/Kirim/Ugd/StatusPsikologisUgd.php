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

    public function keyMilik(): array
    {
        return ['statusPsikologisIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $statusPsikologis = $dataKunjunganUgd['anamnesa']['statusPsikologis'] ?? [];
        $statusAktif = C04ObservationStatusPsikologis::aktif($statusPsikologis);
        $statusTerkirim = (array) $konteks->satuSehat('statusPsikologisIds', []);
        $statusBelumTerkirim = array_diff_key($statusAktif, $statusTerkirim);
        if ($statusAktif === []) {
            return HasilKirim::dilewati('Status psikologis belum dicentang di anamnesa (opsional) — dilewati.');
        }
        if ($statusBelumTerkirim === []) {
            return HasilKirim::sudahTerkirim('Status psikologis sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawatPenerima = $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjunganUgd);
        $waktuPemeriksaan = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();
        $catatanStatusPsikologis = trim((string) ($statusPsikologis['sebutstatusPsikologis'] ?? ''));

        $gagalList = [];
        foreach ($statusBelumTerkirim as $kunciStatus => $petaStatusPsikologis) {
            try {
                $responsObservationStatusPsikologis = $this->createObservation([
                    'patientId'     => $ihsPasien,
                    'encounterId'   => $encounterId,
                    'performerId'   => $ihsPerawatPenerima,
                    'effectiveDate' => $waktuPemeriksaan,
                    'category'      => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'survey', 'display' => 'Survey']]]],
                    'code'          => C04ObservationStatusPsikologis::CODE,
                    'valueCodeableConcept' => ['system' => 'http://snomed.info/sct', 'code' => $petaStatusPsikologis['code'], 'display' => $petaStatusPsikologis['display'],
                        'text' => $petaStatusPsikologis['label'] . ($catatanStatusPsikologis !== '' ? ' — ' . $catatanStatusPsikologis : '')],
                ]);
                if (empty($responsObservationStatusPsikologis['id'])) {
                    $gagalList[] = $petaStatusPsikologis['label'] . ' (respons tanpa id)';
                    continue;
                }
                $statusTerkirim[$kunciStatus] = $responsObservationStatusPsikologis['id'];
            } catch (\Throwable $exception) {
                // Per status: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $petaStatusPsikologis['label'] . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        $konteks->simpan(['statusPsikologisIds' => $statusTerkirim]);

        return empty($gagalList)
            ? HasilKirim::sukses('Status psikologis berhasil dikirim (' . count($statusTerkirim) . ').')
            : HasilKirim::gagalSementara('Sebagian status psikologis gagal: ' . implode('; ', $gagalList));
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

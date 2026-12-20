<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (survey, LOINC 8693-4 Mental status + value SNOMED)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.pengkajianAwalPasienRawatInap…statusEmosional.pilihan (AnamnesaRi::statusEmosional,
// │               Pengkajian Awal perawat, satu pilihan) → C04ObservationStatusPsikologis::aktifRi(); waktu = entryDate.
// │               "Lainnya" tak berkode → tidak dikirim. OPSIONAL.
// │ Menunjuk ke : Patient · Encounter RI · Practitioner (performer = DPJP, boleh kosong seperti kartu lama)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.statusPsikologisIds = [kunci status => id]
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-status-psikologis (2026-12-20), payload sama (Playbook RI
// │               bab 5b). Status yang sudah terkirim dilewati, yang gagal dilaporkan tanpa menghanguskan yang berhasil.
// │               Tanpa sidik (sama StatusPsikologisUgd/Rj) → tak ada "Kirim Update".
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;
use App\Support\Terminologi\C04ObservationStatusPsikologis;

/** Pemeriksaan fungsional — status psikologis RI dari status emosional Pengkajian Awal. */
class StatusPsikologisRi extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        [$kunciStatusEmosional, $labelStatusEmosional] = AnamnesaRi::statusEmosional($dataKunjunganRi);
        $statusAktif = C04ObservationStatusPsikologis::aktifRi($kunciStatusEmosional);
        $statusTerkirim = (array) $konteks->satuSehat('statusPsikologisIds', []);
        $statusBelumTerkirim = array_diff_key($statusAktif, $statusTerkirim);
        if ($statusAktif === []) {
            return HasilKirim::dilewati(($kunciStatusEmosional === ''
                ? 'Status emosional belum diisi di Pengkajian Awal'
                : 'Status emosional "' . $labelStatusEmosional . '" tak punya kode SNOMED') . ' (opsional) — dilewati.');
        }
        if ($statusBelumTerkirim === []) {
            return HasilKirim::sudahTerkirim('Status psikologis sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        $waktuPemeriksaan = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        $gagalList = [];
        foreach ($statusBelumTerkirim as $kunciStatus => $petaStatusPsikologis) {
            try {
                $responsObservationStatusPsikologis = $this->createObservation([
                    'patientId'     => $ihsPasien,
                    'encounterId'   => $encounterId,
                    'performerId'   => $ihsDpjp,
                    'effectiveDate' => $waktuPemeriksaan,
                    'category'      => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'survey', 'display' => 'Survey']]]],
                    'code'          => C04ObservationStatusPsikologis::CODE,
                    // Kartu lama: RI tak punya isian catatan status psikologis → text = label saja.
                    'valueCodeableConcept' => ['system' => 'http://snomed.info/sct', 'code' => $petaStatusPsikologis['code'], 'display' => $petaStatusPsikologis['display'],
                        'text' => $petaStatusPsikologis['label']],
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
        return 'Status emosional belum diisi di Pengkajian Awal, atau tak berkode (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $statusTerkirim = (array) $konteks->satuSehat('statusPsikologisIds', []);
        $pratinjauStatusPsikologisList = [];
        foreach (C04ObservationStatusPsikologis::aktifRi(AnamnesaRi::statusEmosional($konteks->dataKunjungan)[0]) as $kunciStatus => $petaStatusPsikologis) {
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
        $jumlahTarget = count(C04ObservationStatusPsikologis::aktifRi(AnamnesaRi::statusEmosional($konteks->dataKunjungan)[0]));
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')] : [],
        );
    }
}

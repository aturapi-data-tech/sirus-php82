<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure (ICD-9-CM)
// │ Jalur       : RJ
// │ Arah data   : procedure[] (procedureId = ICD-9-CM, procedureDesc) — ditulis rm-diagnosa-rj-actions
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter, bila IHS-nya ada)
// │ Urutan kirim: sesudah head-to-toe
// │ Simpan key  : satusehat.procedureIds
// │ Dipakai oleh: kartu umum
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ProcedureTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;

/**
 * Tindakan medis RJ: satu Procedure per tindakan ber-ICD-9-CM. Sekali kirim untuk semua tindakan —
 * `procedureIds` sudah berisi → tidak dikirim lagi. Tindakan tanpa kode dilewati.
 */
class ProcedureRj extends LangkahKirim
{
    use ProcedureTrait;

    private const SISTEM_ICD9CM = 'http://hl7.org/fhir/sid/icd-9-cm';

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'procedure';
    }

    public function judul(): string
    {
        return 'Procedure';
    }

    public function keterangan(): string
    {
        return 'Tindakan medis (ICD-9-CM).';
    }

    public function keyMilik(): array
    {
        return ['procedureIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw new \DomainException('Kirim Encounter terlebih dahulu.');
        if (!empty($konteks->satuSehat('procedureIds'))) {
            return HasilKirim::sudahTerkirim('Tindakan sudah pernah dikirim.');
        }

        $data = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($data) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Dokter boleh kosong (sama dengan kartu lama): performer dihilangkan trait.
        $ihsDokter = $this->sumberDataRj->ihsDokter($data);
        $tanggalKunjungan = $this->sumberDataRj->tanggal((string) ($data['rjDate'] ?? ''), 'Tanggal kunjungan');

        $tindakanList = $data['procedure'] ?? [];
        if (empty($tindakanList)) {
            throw new \DomainException('Tidak ada data tindakan.');
        }

        $procedureIdList = [];
        try {
            foreach ($tindakanList as $tindakan) {
                $kode = $tindakan['procedureId'] ?? '';
                if (empty($kode)) {
                    continue;
                }
                $respons = $this->createProcedure([
                    'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDokter,
                    'code' => $kode, 'display' => $tindakan['procedureDesc'] ?? '', 'codeSystem' => self::SISTEM_ICD9CM,
                    'performedDateTime' => $tanggalKunjungan->toIso8601String(),
                ]);
                $procedureIdList[] = (string) ($respons['id'] ?? '')
                    ?: throw new \RuntimeException("SATUSEHAT tidak mengembalikan id Procedure {$kode}.");
            }
        } catch (\Throwable $exception) {
            // Id yang TERLANJUR terbentuk di SATUSEHAT disimpan dulu sebelum galat diteruskan — tanpa ini
            // percobaan berikutnya menumpuk resource yatim. Gagal menyimpan tidak boleh menutupi galat aslinya.
            try {
                $konteks->simpan(['procedureIds' => $procedureIdList]);
            } catch (\Throwable) {
            }
            throw $exception;
        }

        $konteks->simpan(['procedureIds' => $procedureIdList]);

        return HasilKirim::sukses('Tindakan berhasil dikirim (' . count($procedureIdList) . ' item).');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tindakan ber-ICD-9-CM di EMR — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $barisList = [];
        foreach ($konteks->dataKunjungan['procedure'] ?? [] as $urutan => $tindakan) {
            $kode = trim((string) ($tindakan['procedureId'] ?? ''));
            if ($kode === '') {
                continue;
            }
            $barisList[] = ['label' => 'Tindakan ' . ($urutan + 1), 'nilai' => $kode, 'ket' => (string) ($tindakan['procedureDesc'] ?? '')];
        }

        return $barisList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count($konteks->satuSehat('procedureIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')] : [],
        );
    }
}

<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (problem-list-item, SNOMED CT) — Playbook RJ bab 3b
// │ Jalur       : RJ
// │ Arah data   : anamnesa.keluhanPenyerta.snomedList[] (baris dari App\Support\KeluhanPenyerta, diisi di
// │               Coding SATUSEHAT) + rjDate + IHS Perawat Penerima (cadangan dr_uuid) → satu Condition per kode
// │ Menunjuk ke : Patient · Encounter · Practitioner (recorder = Perawat Penerima, cadangan dokter poli)
// │ Urutan kirim: sesudah chief-complaint
// │ Simpan key  : satusehat.keluhanPenyertaIds = [snomedCode => conditionId]
// │ Dipakai oleh: kartu umum
// │ Catatan     : OPSIONAL — daftar kosong = dilewati. Kode yang sudah terkirim tak dikirim ulang
// │               (tambahan / yang gagal bisa dikirim susulan).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\KeluhanPenyerta;

/** Keluhan penyerta RJ: satu Condition per kode SNOMED; satu kode gagal tidak menghanguskan yang berhasil. */
class KeluhanPenyertaRj extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'keluhan-penyerta';
    }

    public function judul(): string
    {
        return 'Keluhan Penyerta';
    }

    public function keterangan(): string
    {
        return 'Keluhan lain yang menyertai (SNOMED CT), opsional.';
    }

    public function keyMilik(): array
    {
        return ['keluhanPenyertaIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $snomedList = $this->snomedList($konteks->dataKunjungan);
        if (empty($snomedList)) {
            return HasilKirim::dilewati(trim((string) ($konteks->dataKunjungan['anamnesa']['keluhanPenyerta']['keluhanPenyerta'] ?? '')) !== ''
                ? 'Keluhan penyerta baru berupa teks — isi kode SNOMED-nya lewat menu Coding SATUSEHAT supaya bisa dikirim.'
                : 'Tidak ada keluhan penyerta di anamnesa — dilewati.');
        }

        $keluhanPenyertaIds = (array) $konteks->satuSehat('keluhanPenyertaIds', []);
        $belumTerkirimList = array_filter($snomedList, fn($snomedKeluhanPenyerta) => !isset($keluhanPenyertaIds[$snomedKeluhanPenyerta['snomedCode'] ?? '']));
        if (empty($belumTerkirimList)) {
            return HasilKirim::sudahTerkirim('Semua kode keluhan penyerta sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($konteks->dataKunjungan);
        $waktuIso = $this->sumberDataRj->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $gagalList = [];
        foreach ($belumTerkirimList as $snomedKeluhanPenyerta) {
            $namaKeluhan = KeluhanPenyerta::namaBaris($snomedKeluhanPenyerta);
            try {
                $responsKeluhanPenyerta = $this->createAdditionalComplaint([
                    'patientId'      => $ihsPasien,
                    'encounterId'    => $encounterId,
                    'snomedCode'     => $snomedKeluhanPenyerta['snomedCode'],
                    'snomedDisplay'  => $snomedKeluhanPenyerta['snomedDisplayEn'] ?? '',
                    'teks'           => $snomedKeluhanPenyerta['snomedDisplayId'] ?? '',
                    'waktuIso'       => $waktuIso,
                    'practitionerId' => $ihsPerawat,
                ]);
                if (empty($responsKeluhanPenyerta['id'])) {
                    $gagalList[] = $namaKeluhan . ' (respons tanpa id)';
                    continue;
                }
                $keluhanPenyertaIds[$snomedKeluhanPenyerta['snomedCode']] = $responsKeluhanPenyerta['id'];
            } catch (\Throwable $exception) {
                // Per kode: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $namaKeluhan . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        $konteks->simpan(['keluhanPenyertaIds' => $keluhanPenyertaIds]);

        return empty($gagalList)
            ? HasilKirim::sukses('Keluhan penyerta berhasil dikirim (' . count($keluhanPenyertaIds) . ' kode).')
            : HasilKirim::gagalSementara('Sebagian keluhan penyerta gagal: ' . implode('; ', $gagalList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada keluhan penyerta di anamnesa (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $keluhanPenyertaIds = (array) $konteks->satuSehat('keluhanPenyertaIds', []);

        return array_map(fn($snomedKeluhanPenyerta) => [
            'label' => KeluhanPenyerta::namaBaris($snomedKeluhanPenyerta),
            'nilai' => (string) ($snomedKeluhanPenyerta['snomedCode'] ?? ''),
            'ket' => isset($keluhanPenyertaIds[$snomedKeluhanPenyerta['snomedCode'] ?? '']) ? 'sudah terkirim' : 'akan dikirim',
        ], $this->snomedList($konteks->dataKunjungan));
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('keluhanPenyertaIds', []));
        $jumlahKode = count($this->snomedList($konteks->dataKunjungan));
        $jumlahTuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahKode;

        return new KeadaanKartu(
            terkirim: $jumlahTuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahKode} kode terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris kode keluhan penyerta (App\Support\KeluhanPenyerta) */
    private function snomedList(array $dataDaftarPoliRJ): array
    {
        return array_values((array) ($dataDaftarPoliRJ['anamnesa']['keluhanPenyerta']['snomedList'] ?? []));
    }
}

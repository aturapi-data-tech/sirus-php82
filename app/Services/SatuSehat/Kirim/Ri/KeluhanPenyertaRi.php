<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Condition (problem-list-item, SNOMED CT) — Playbook RI bab 3b
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.kodingSatuSehat.keluhanPenyerta.snomedList[] (baris dari
// │               App\Support\KeluhanPenyerta, diisi di Coding SATUSEHAT RI) · teks AnamnesaRi::keluhanPenyerta()
// │               (hanya untuk pesan) · entryDate · drId DPJP → dr_uuid
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (recorder, bila IHS-nya ada)
// │ Urutan kirim: sesudah chief-complaint
// │ Simpan key  : satusehat.keluhanPenyertaIds = [snomedCode => conditionId]
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-keluhan-penyerta (2026-12-20), logika sama.
// │               OPSIONAL — daftar kosong = dilewati. Kode yang sudah terkirim tak dikirim ulang
// │               (tambahan / yang gagal bisa dikirim susulan).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ConditionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;
use App\Support\KeluhanPenyerta;

/** Keluhan penyerta RI: satu Condition per kode SNOMED; satu kode gagal tidak menghanguskan yang berhasil. */
class KeluhanPenyertaRi extends LangkahKirim
{
    use ConditionTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        $dataKunjunganRi = $konteks->dataKunjungan;
        $snomedList = $this->snomedList($dataKunjunganRi);
        if ($snomedList === []) {
            return HasilKirim::dilewati(AnamnesaRi::keluhanPenyerta($dataKunjunganRi) !== ''
                ? 'Keluhan penyerta baru berupa teks — isi kode SNOMED-nya lewat menu Coding SATUSEHAT supaya bisa dikirim.'
                : 'Tidak ada keluhan penyerta (Pengkajian Dokter) — dilewati.');
        }

        $keluhanPenyertaIds = (array) $konteks->satuSehat('keluhanPenyertaIds', []);
        $belumTerkirimList = array_filter($snomedList, fn($snomedKeluhanPenyerta) => !isset($keluhanPenyertaIds[$snomedKeluhanPenyerta['snomedCode'] ?? '']));
        if ($belumTerkirimList === []) {
            return HasilKirim::sudahTerkirim('Semua kode keluhan penyerta sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // DPJP boleh kosong (sama dengan kartu lama): builder yang memutuskan.
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        $waktuIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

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
                    'practitionerId' => $ihsDpjp,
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

        return $gagalList === []
            ? HasilKirim::sukses('Keluhan penyerta berhasil dikirim (' . count($keluhanPenyertaIds) . ' kode).')
            : HasilKirim::gagalSementara('Sebagian keluhan penyerta gagal: ' . implode('; ', $gagalList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada keluhan penyerta (teks di Pengkajian Dokter, kode di Coding SATUSEHAT) — opsional.';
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
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahKode;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahKode} kode terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris kode keluhan penyerta (App\Support\KeluhanPenyerta) dari node Coding SATUSEHAT RI */
    private function snomedList(array $dataKunjunganRi): array
    {
        return array_values((array) (AnamnesaRi::koding($dataKunjunganRi, 'keluhanPenyerta')['snomedList'] ?? []));
    }
}

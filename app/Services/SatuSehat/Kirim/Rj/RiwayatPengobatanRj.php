<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → MedicationStatement (KFA) — Playbook RJ bab 3f
// │ Jalur       : RJ
// │ Arah data   : anamnesa.riwayatPengobatan.obatList[] (baris dari App\Support\RiwayatPengobatan, KFA dari
// │               master obat, diisi di Coding SATUSEHAT) + rjDate + IHS Perawat Penerima (cadangan dr_uuid)
// │ Menunjuk ke : Patient · Encounter · Practitioner (informationSource)
// │ Urutan kirim: sesudah riwayat-keluarga
// │ Simpan key  : satusehat.riwayatPengobatanIds = [productId => id]
// │ Dipakai oleh: kartu umum
// │ Catatan     : OPSIONAL — daftar kosong = dilewati. Obat yang sudah terkirim tak dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationStatementTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\RiwayatPengobatan;

/** Riwayat pengobatan RJ: satu MedicationStatement per obat; satu gagal tak menghanguskan yang lain. */
class RiwayatPengobatanRj extends LangkahKirim
{
    use MedicationStatementTrait;

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'riwayat-pengobatan';
    }

    public function judul(): string
    {
        return 'Riwayat Pengobatan';
    }

    public function keterangan(): string
    {
        return 'MedicationStatement (KFA), opsional.';
    }

    public function keyMilik(): array
    {
        return ['riwayatPengobatanIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $obatList = $this->obatList($konteks->dataKunjungan);
        if (empty($obatList)) {
            return HasilKirim::dilewati('Belum ada obat riwayat pengobatan — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $riwayatPengobatanIds = (array) $konteks->satuSehat('riwayatPengobatanIds', []);
        $belumTerkirimList = array_filter($obatList, fn($obat) => !isset($riwayatPengobatanIds[$obat['productId'] ?? '']));
        if (empty($belumTerkirimList)) {
            return HasilKirim::sudahTerkirim('Semua riwayat pengobatan sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRj->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($konteks->dataKunjungan);
        $waktuIso = $this->sumberDataRj->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        $gagalList = [];
        foreach ($belumTerkirimList as $obat) {
            $namaObat = (string) ($obat['namaObat'] ?? '-');
            try {
                $respons = $this->createMedicationStatement([
                    'patientId'      => $ihsPasien,
                    'encounterId'    => $encounterId,
                    'status'         => $obat['status'] ?? 'active',
                    'kfaCode'        => $obat['kfaCode'] ?? '',
                    'kfaDisplay'     => $obat['kfaDisplay'] ?? '',
                    'namaObat'       => $namaObat,
                    'aturanPakai'    => $obat['aturanPakai'] ?? '',
                    'waktuIso'       => $waktuIso,
                    'practitionerId' => $ihsPerawat,
                ]);
                if (empty($respons['id'])) {
                    $gagalList[] = $namaObat . ' (respons tanpa id)';
                    continue;
                }
                $riwayatPengobatanIds[$obat['productId']] = $respons['id'];
            } catch (\Throwable $exception) {
                // Per obat: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $namaObat . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        $konteks->simpan(['riwayatPengobatanIds' => $riwayatPengobatanIds]);

        return empty($gagalList)
            ? HasilKirim::sukses('Riwayat pengobatan berhasil dikirim (' . count($riwayatPengobatanIds) . ' obat).')
            : HasilKirim::gagalSementara('Sebagian riwayat pengobatan gagal: ' . implode('; ', $gagalList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada obat riwayat pengobatan — isi lewat menu Coding SATUSEHAT (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $riwayatPengobatanIds = (array) $konteks->satuSehat('riwayatPengobatanIds', []);

        return array_map(fn($obat) => [
            'label' => (string) ($obat['namaObat'] ?? '-'),
            'nilai' => 'KFA ' . ($obat['kfaCode'] ?? ''),
            'ket' => RiwayatPengobatan::labelStatus($obat['status'] ?? '')
                . (isset($riwayatPengobatanIds[$obat['productId'] ?? '']) ? ' — sudah terkirim' : ' — akan dikirim'),
        ], $this->obatList($konteks->dataKunjungan));
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('riwayatPengobatanIds', []));
        $jumlahObat = count($this->obatList($konteks->dataKunjungan));
        $tuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahObat;

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahObat} terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris obat riwayat pengobatan (App\Support\RiwayatPengobatan) */
    private function obatList(array $dataDaftarPoliRJ): array
    {
        return array_values((array) ($dataDaftarPoliRJ['anamnesa']['riwayatPengobatan']['obatList'] ?? []));
    }
}

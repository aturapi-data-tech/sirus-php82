<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → MedicationStatement (KFA) — Playbook IGD bab 4e (port RJ 3f)
// │ Jalur       : UGD
// │ Arah data   : anamnesa.riwayatPengobatan.obatList[] (baris dari App\Support\RiwayatPengobatan, KFA dari
// │               master obat, diisi di Coding SATUSEHAT UGD) + rjDate + IHS dokter UGD (dr_uuid)
// │ Menunjuk ke : Patient · Encounter · Practitioner (informationSource = Perawat Penerima (cadangan dokter UGD))
// │ Urutan kirim: sesudah riwayat-keluarga
// │ Simpan key  : satusehat.riwayatPengobatanIds = [productId => id]
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-riwayat-pengobatan (2026-12-20). OPSIONAL —
// │               daftar kosong = dilewati. Obat yang sudah terkirim tak dikirim ulang. informationSource TETAP
// │               dokter UGD seperti kartu lama (RJ memakai Perawat Penerima).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationStatementTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\RiwayatPengobatan;

/** Riwayat pengobatan UGD: satu MedicationStatement per obat; satu gagal tak menghanguskan yang lain. */
class RiwayatPengobatanUgd extends LangkahKirim
{
    use MedicationStatementTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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
        $obatRiwayatPengobatanList = $this->obatRiwayatPengobatanList($konteks->dataKunjungan);
        if (empty($obatRiwayatPengobatanList)) {
            return HasilKirim::dilewati('Belum ada obat riwayat pengobatan — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $riwayatPengobatanIds = (array) $konteks->satuSehat('riwayatPengobatanIds', []);
        $belumTerkirimList = array_filter($obatRiwayatPengobatanList, fn($obatRiwayatPengobatan) => !isset($riwayatPengobatanIds[$obatRiwayatPengobatan['productId'] ?? '']));
        if (empty($belumTerkirimList)) {
            return HasilKirim::sudahTerkirim('Semua riwayat pengobatan sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Kartu lama: dr_uuid dokter UGD, boleh kosong (builder yang memutuskan).
        $ihsPerawatPenerimaUgd = $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($konteks->dataKunjungan);
        $waktuIso = $this->sumberDataUgd->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)')->toIso8601String();

        $gagalList = [];
        foreach ($belumTerkirimList as $obatRiwayatPengobatan) {
            $namaObat = (string) ($obatRiwayatPengobatan['namaObat'] ?? '-');
            try {
                $responsMedicationStatement = $this->createMedicationStatement([
                    'patientId'      => $ihsPasien,
                    'encounterId'    => $encounterId,
                    'status'         => $obatRiwayatPengobatan['status'] ?? 'active',
                    'kfaCode'        => $obatRiwayatPengobatan['kfaCode'] ?? '',
                    'kfaDisplay'     => $obatRiwayatPengobatan['kfaDisplay'] ?? '',
                    'namaObat'       => $namaObat,
                    'aturanPakai'    => $obatRiwayatPengobatan['aturanPakai'] ?? '',
                    'waktuIso'       => $waktuIso,
                    'practitionerId' => $ihsPerawatPenerimaUgd,
                ]);
                if (empty($responsMedicationStatement['id'])) {
                    $gagalList[] = $namaObat . ' (respons tanpa id)';
                    continue;
                }
                $riwayatPengobatanIds[$obatRiwayatPengobatan['productId']] = $responsMedicationStatement['id'];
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

        return array_map(fn($obatRiwayatPengobatan) => [
            'label' => (string) ($obatRiwayatPengobatan['namaObat'] ?? '-'),
            'nilai' => 'KFA ' . ($obatRiwayatPengobatan['kfaCode'] ?? ''),
            'ket' => RiwayatPengobatan::labelStatus($obatRiwayatPengobatan['status'] ?? '')
                . (isset($riwayatPengobatanIds[$obatRiwayatPengobatan['productId'] ?? '']) ? ' — sudah terkirim' : ' — akan dikirim'),
        ], $this->obatRiwayatPengobatanList($konteks->dataKunjungan));
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('riwayatPengobatanIds', []));
        $jumlahObat = count($this->obatRiwayatPengobatanList($konteks->dataKunjungan));
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahObat;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahObat} terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris obat riwayat pengobatan (App\Support\RiwayatPengobatan) */
    private function obatRiwayatPengobatanList(array $dataKunjunganUgd): array
    {
        return array_values((array) ($dataKunjunganUgd['anamnesa']['riwayatPengobatan']['obatList'] ?? []));
    }
}

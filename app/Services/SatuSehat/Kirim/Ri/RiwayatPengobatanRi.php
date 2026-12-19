<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → MedicationStatement (KFA) — Playbook RI bab 3f
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.kodingSatuSehat.riwayatPengobatan.obatList[] (AnamnesaRi::koding; baris dari
// │               App\Support\RiwayatPengobatan, KFA dari master obat, diisi di layar Coding SATUSEHAT RI)
// │               + entryDate (waktu) + drId DPJP → dr_uuid (informationSource, boleh kosong)
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (bila IHS-nya ada)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.riwayatPengobatanIds = [productId => id]
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-riwayat-pengobatan (2026-12-20), logika sama. OPSIONAL —
// │               daftar kosong = dilewati. Obat yang sudah terkirim tak dikirim ulang; satu obat gagal tak
// │               menghanguskan yang berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\MedicationStatementTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;
use App\Support\RiwayatPengobatan;

/** Riwayat pengobatan RI: satu MedicationStatement per obat. */
class RiwayatPengobatanRi extends LangkahKirim
{
    use MedicationStatementTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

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
        return 'MedicationStatement (KFA) dari Coding SATUSEHAT RI, opsional.';
    }

    public function keyMilik(): array
    {
        return ['riwayatPengobatanIds'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganRi = $konteks->dataKunjungan;
        $obatRiwayatPengobatanList = $this->obatRiwayatPengobatanList($dataKunjunganRi);
        if ($obatRiwayatPengobatanList === []) {
            return HasilKirim::dilewati('Belum ada obat riwayat pengobatan — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $riwayatPengobatanIds = (array) $konteks->satuSehat('riwayatPengobatanIds', []);
        $belumTerkirimList = array_filter($obatRiwayatPengobatanList,
            fn($obatRiwayatPengobatan) => !isset($riwayatPengobatanIds[$obatRiwayatPengobatan['productId'] ?? '']));
        if ($belumTerkirimList === []) {
            return HasilKirim::sudahTerkirim('Semua riwayat pengobatan sudah pernah dikirim.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Kartu lama: dr_uuid DPJP, boleh kosong (builder yang memutuskan).
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        $waktuIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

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
                    'practitionerId' => $ihsDpjp,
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

        return $gagalList === []
            ? HasilKirim::sukses('Riwayat pengobatan berhasil dikirim (' . count($riwayatPengobatanIds) . ' obat).')
            : HasilKirim::gagalSementara('Sebagian riwayat pengobatan gagal: ' . implode('; ', $gagalList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada obat riwayat pengobatan — isi lewat menu Coding SATUSEHAT RI (opsional).';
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

    /** @return list<array> baris obat riwayat pengobatan (App\Support\RiwayatPengobatan) dari Coding SATUSEHAT RI */
    private function obatRiwayatPengobatanList(array $dataKunjunganRi): array
    {
        return array_values((array) (AnamnesaRi::koding($dataKunjunganRi, 'riwayatPengobatan')['obatList'] ?? []));
    }
}

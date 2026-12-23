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

    /** Ber-sidik per item (kirimPerItem): isi berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['riwayatPengobatanIds', 'riwayatPengobatanSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $obatList = $this->obatList($konteks->dataKunjungan);
        if (empty($obatList)) {
            return HasilKirim::dilewati('Belum ada obat riwayat pengobatan — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $riwayatPengobatanIds = (array) $konteks->satuSehat('riwayatPengobatanIds', []);

        $ihsPasien = $this->sumberDataRj->ihsPasien($konteks->dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawat = $this->sumberDataRj->ihsPerawatAtauDokter($konteks->dataKunjungan);
        $waktuIso = $this->sumberDataRj->tanggal((string) ($konteks->dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan')->toIso8601String();

        // Per item, ber-sidik (kirimPerItem): item baru → POST, isi berubah → PUT ke id yang sama, sama → dilewati.
        $payloadRiwayatPengobatanPerKunci = [];
        foreach ($obatList as $obatRiwayatPengobatan) {
            $namaObat = (string) ($obatRiwayatPengobatan['namaObat'] ?? '-');
            $payloadRiwayatPengobatanPerKunci[(string) $obatRiwayatPengobatan['productId']] = [
                'patientId'      => $ihsPasien,
                'encounterId'    => $encounterId,
                'status'         => $obatRiwayatPengobatan['status'] ?? 'active',
                'kfaCode'        => $obatRiwayatPengobatan['kfaCode'] ?? '',
                'kfaDisplay'     => $obatRiwayatPengobatan['kfaDisplay'] ?? '',
                'namaObat'       => $namaObat,
                'aturanPakai'    => $obatRiwayatPengobatan['aturanPakai'] ?? '',
                'waktuIso'       => $waktuIso,
                'practitionerId' => $ihsPerawat,
            ];
        }
        $hasilKirimRiwayatPengobatan = $this->kirimPerItem($riwayatPengobatanIds, $payloadRiwayatPengobatanPerKunci,
            fn(array $payloadRiwayatPengobatan) => (string) ($this->createMedicationStatement($payloadRiwayatPengobatan)['id'] ?? ''),
            fn(array $idRiwayatPengobatanPerKunci, array $sidikRiwayatPengobatanPerKunci) => $konteks->simpan(['riwayatPengobatanIds' => $idRiwayatPengobatanPerKunci, 'riwayatPengobatanSidik' => $sidikRiwayatPengobatanPerKunci]),
            (array) $konteks->satuSehat('riwayatPengobatanSidik', []));

        return $this->hasilKirimBanyakItem($hasilKirimRiwayatPengobatan, 'Riwayat pengobatan', 'obat');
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
        ], $this->obatList($konteks->dataKunjungan));
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('riwayatPengobatanIds', []));
        $jumlahObat = count($this->obatList($konteks->dataKunjungan));
        $jumlahTuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahObat;

        return new KeadaanKartu(
            terkirim: $jumlahTuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahObat} terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris obat riwayat pengobatan (App\Support\RiwayatPengobatan) */
    private function obatList(array $dataDaftarPoliRJ): array
    {
        return array_values((array) ($dataDaftarPoliRJ['anamnesa']['riwayatPengobatan']['obatList'] ?? []));
    }
}

<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → FamilyMemberHistory (SNOMED CT) — Playbook RI bab 3e
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.kodingSatuSehat.riwayatPenyakitKeluarga.snomedList[] (AnamnesaRi::koding; baris dari
// │               App\Support\RiwayatPenyakitKeluarga, diisi di layar Coding SATUSEHAT RI: hubungan, snomedCode,
// │               keterangan) + entryDate (tanggal masuk rawat inap)
// │ Menunjuk ke : Patient
// │ Urutan kirim: sesudah Encounter (resource hanya menunjuk Patient, tapi kartu lama tetap mensyaratkan Encounter)
// │ Simpan key  : satusehat.riwayatPenyakitKeluargaIds = ['HUBUNGAN:snomed' => id]
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-riwayat-keluarga (2026-12-20), logika sama. OPSIONAL —
// │               daftar kosong = dilewati. Yang sudah terkirim tak dikirim ulang; satu baris gagal tak menghanguskan
// │               yang berhasil.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\FamilyMemberHistoryTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\AnamnesaRi;
use App\Support\RiwayatPenyakitKeluarga;

/** Riwayat penyakit keluarga RI: satu FamilyMemberHistory per hubungan+kode. */
class RiwayatKeluargaRi extends LangkahKirim
{
    use FamilyMemberHistoryTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'riwayat-keluarga';
    }

    public function judul(): string
    {
        return 'Riwayat Penyakit Keluarga';
    }

    public function keterangan(): string
    {
        return 'FamilyMemberHistory (SNOMED CT) dari Coding SATUSEHAT RI, opsional.';
    }

    /** Ber-sidik per item (kirimPerItem): isi berubah sesudah terkirim → kartu kuning "Kirim Update" → PUT. */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['riwayatPenyakitKeluargaIds', 'riwayatPenyakitKeluargaSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $konteks->satuSehat('encounterId') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganRi = $konteks->dataKunjungan;
        $snomedRiwayatKeluargaList = $this->snomedRiwayatKeluargaList($dataKunjunganRi);
        if ($snomedRiwayatKeluargaList === []) {
            return HasilKirim::dilewati('Belum ada kode riwayat penyakit keluarga — isi lewat menu Coding SATUSEHAT (opsional), dilewati.');
        }

        $riwayatKeluargaIds = (array) $konteks->satuSehat('riwayatPenyakitKeluargaIds', []);

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $tanggalIso = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        // Per item, ber-sidik (kirimPerItem): item baru → POST, isi berubah → PUT ke id yang sama, sama → dilewati.
        $payloadRiwayatPenyakitKeluargaPerKunci = [];
        foreach ($snomedRiwayatKeluargaList as $snomedRiwayatKeluarga) {
            $namaRiwayat = $this->namaRiwayat($snomedRiwayatKeluarga);
            $payloadRiwayatPenyakitKeluargaPerKunci[(string) RiwayatPenyakitKeluarga::kunci($snomedRiwayatKeluarga)] = [
                'patientId'     => $ihsPasien,
                'hubungan'      => $snomedRiwayatKeluarga['hubungan'] ?? '',
                'snomedCode'    => $snomedRiwayatKeluarga['snomedCode'] ?? '',
                'snomedDisplay' => $snomedRiwayatKeluarga['snomedDisplayEn'] ?? '',
                'teks'          => $snomedRiwayatKeluarga['snomedDisplayId'] ?? '',
                'keterangan'    => $snomedRiwayatKeluarga['keterangan'] ?? '',
                'tanggalIso'    => $tanggalIso,
            ];
        }
        $hasilKirimRiwayatPenyakitKeluarga = $this->kirimPerItem($riwayatKeluargaIds, $payloadRiwayatPenyakitKeluargaPerKunci,
            fn(array $payloadRiwayatPenyakitKeluarga) => (string) ($this->createFamilyMemberHistory($payloadRiwayatPenyakitKeluarga)['id'] ?? ''),
            fn(array $idRiwayatPenyakitKeluargaPerKunci, array $sidikRiwayatPenyakitKeluargaPerKunci) => $konteks->simpan(['riwayatPenyakitKeluargaIds' => $idRiwayatPenyakitKeluargaPerKunci, 'riwayatPenyakitKeluargaSidik' => $sidikRiwayatPenyakitKeluargaPerKunci]),
            (array) $konteks->satuSehat('riwayatPenyakitKeluargaSidik', []));

        return $this->hasilKirimBanyakItem($hasilKirimRiwayatPenyakitKeluarga, 'Riwayat penyakit keluarga', 'kode');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada kode riwayat penyakit keluarga — isi lewat menu Coding SATUSEHAT RI (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $riwayatKeluargaIds = (array) $konteks->satuSehat('riwayatPenyakitKeluargaIds', []);

        return array_map(fn($snomedRiwayatKeluarga) => [
            'label' => $this->namaRiwayat($snomedRiwayatKeluarga),
            'nilai' => (string) ($snomedRiwayatKeluarga['snomedCode'] ?? ''),
            'ket' => isset($riwayatKeluargaIds[RiwayatPenyakitKeluarga::kunci($snomedRiwayatKeluarga)]) ? 'sudah terkirim' : 'akan dikirim',
        ], $this->snomedRiwayatKeluargaList($konteks->dataKunjungan));
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('riwayatPenyakitKeluargaIds', []));
        $jumlahKode = count($this->snomedRiwayatKeluargaList($konteks->dataKunjungan));
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahKode;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahKode} terkirim", 'sukses')] : [],
        );
    }

    /** @return list<array> baris riwayat keluarga (App\Support\RiwayatPenyakitKeluarga) dari Coding SATUSEHAT RI */
    private function snomedRiwayatKeluargaList(array $dataKunjunganRi): array
    {
        return array_values((array) (AnamnesaRi::koding($dataKunjunganRi, 'riwayatPenyakitKeluarga')['snomedList'] ?? []));
    }

    /** "Hubungan — nama penyakit", untuk pratinjau & pesan gagal. */
    private function namaRiwayat(array $snomedRiwayatKeluarga): string
    {
        return RiwayatPenyakitKeluarga::labelHubungan($snomedRiwayatKeluarga['hubungan'] ?? '') . ' — ' . RiwayatPenyakitKeluarga::namaBaris($snomedRiwayatKeluarga);
    }
}

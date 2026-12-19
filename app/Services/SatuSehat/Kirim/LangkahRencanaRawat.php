<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → CarePlan (Rencana Rawat Pasien)
// │ Jalur       : RJ · UGD (kelas turunan Rj\RencanaRawatRj, Ugd\RencanaRawatUgd)
// │ Arah data   : perencanaan.terapi.terapi (teks terapi dokter) → title/description/activity ·
// │               perencanaan.pengkajianMedis.waktuPemeriksaan → rjDate (created)
// │ Menunjuk ke : Patient · Encounter · Practitioner (author = dokter)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.rencanaRawatIdPerItem · rencanaRawatSidikPerItem (satu item "terapi")
// │ Catatan     : Playbook IGD v6.1 bab 10 / RJ v7.0 bab 8. Teks bebas (diuji staging 2026-12-20, 201). OPSIONAL —
// │               terapi kosong = dilewati. Terapi diubah sesudah terkirim → sidik → PUT (Kirim Update).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use Carbon\Carbon;

/** Rencana rawat (terapi dokter) → satu CarePlan per kunjungan. Logika bersama RJ & UGD. */
abstract class LangkahRencanaRawat extends LangkahKirim
{
    private const KUNCI_ITEM = 'terapi';

    /** Kategori CarePlan per jalur (UGD: Kemkes TK000068; RJ: SNOMED 736271009). */
    abstract protected function kategoriCarePlan(): array;

    abstract protected function ihsPasien(array $dataKunjungan): string;

    abstract protected function ihsDokter(array $dataKunjungan): string;

    abstract protected function tanggal(string $teksTanggal, string $namaData): Carbon;

    public function nama(): string
    {
        return 'rencana-rawat';
    }

    public function judul(): string
    {
        return 'Rencana Rawat';
    }

    public function keterangan(): string
    {
        return 'Rencana rawat pasien (CarePlan) dari terapi dokter, opsional.';
    }

    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['rencanaRawatIdPerItem', 'rencanaRawatSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjungan = $konteks->dataKunjungan;
        $teksTerapi = $this->teksTerapi($dataKunjungan);
        if ($teksTerapi === '') {
            return HasilKirim::dilewati('Terapi di Perencanaan belum diisi (opsional) — dilewati.');
        }

        $ihsPasien = $this->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokter = $this->ihsDokter($dataKunjungan) ?: throw new \DomainException('IHS dokter (dr_uuid) kosong — lengkapi di master dokter.');
        $jamPemeriksaanDokter = trim((string) ($dataKunjungan['perencanaan']['pengkajianMedis']['waktuPemeriksaan'] ?? ''));
        $waktuRencana = $jamPemeriksaanDokter !== ''
            ? $this->tanggal($jamPemeriksaanDokter, 'Waktu pemeriksaan dokter')
            : $this->tanggal((string) ($dataKunjungan['rjDate'] ?? ''), 'Tanggal kunjungan (rj_date)');

        $payloadCarePlan = [
            'resourceType' => 'CarePlan',
            'status' => 'active',
            'intent' => 'plan',
            'category' => [$this->kategoriCarePlan()],
            'title' => 'Rencana Rawat Pasien',
            'description' => $teksTerapi,
            'subject' => ['reference' => "Patient/{$ihsPasien}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'created' => $waktuRencana->toIso8601String(),
            'author' => ['reference' => "Practitioner/{$ihsDokter}"],
            // activity.detail.status WAJIB (playbook) — rencana terapi belum dikerjakan saat ditulis.
            'activity' => [['detail' => ['status' => 'not-started', 'description' => $teksTerapi]]],
        ];

        $hasilPerItem = $this->kirimPerItem((array) $konteks->satuSehat('rencanaRawatIdPerItem', []), [self::KUNCI_ITEM => $payloadCarePlan],
            fn(array $itemKirim) => (string) ($this->makeRequest('post', '/CarePlan', $itemKirim)['id'] ?? ''),
            fn(array $idPerItem, array $sidikPerItem) => $konteks->simpan(['rencanaRawatIdPerItem' => $idPerItem, 'rencanaRawatSidikPerItem' => $sidikPerItem]),
            (array) $konteks->satuSehat('rencanaRawatSidikPerItem', []));

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id CarePlan rencana rawat.');
        }
        if ($hasilPerItem['jumlahBaru'] > 0) {
            return HasilKirim::sukses('Rencana rawat terkirim (CarePlan ' . $hasilPerItem['petaId'][self::KUNCI_ITEM] . ').');
        }
        if ($hasilPerItem['jumlahDiperbarui'] > 0) {
            return HasilKirim::sukses('Rencana rawat diperbarui (terapi berubah).');
        }

        return HasilKirim::sudahTerkirim('Rencana rawat sudah terkirim.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Terapi di Perencanaan belum diisi (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $teksTerapi = $this->teksTerapi($konteks->dataKunjungan);

        return $teksTerapi === '' ? [] : [['label' => 'Rencana rawat (terapi dokter)', 'nilai' => $teksTerapi]];
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $idCarePlan = (string) (((array) $konteks->satuSehat('rencanaRawatIdPerItem', []))[self::KUNCI_ITEM] ?? '');

        return new KeadaanKartu(
            terkirim: $idCarePlan !== '',
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $idCarePlan !== '' ? 'Terkirim' : 'Kirim',
            catatanList: $idCarePlan !== '' ? [KeadaanKartu::catatan("ID: {$idCarePlan}", 'sukses')] : [],
        );
    }

    private function teksTerapi(array $dataKunjungan): string
    {
        return trim((string) ($dataKunjungan['perencanaan']['terapi']['terapi'] ?? ''));
    }
}

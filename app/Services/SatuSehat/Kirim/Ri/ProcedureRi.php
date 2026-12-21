<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure (ICD-9-CM)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.procedure[] (procedureId = ICD-9-CM, procedureDesc; cadangan kodeIcd9/descIcd9)
// │               — RI tak punya tabel prosedur relasional · entryDate (performedDateTime) · drId DPJP → dr_uuid
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (performer, bila IHS-nya ada)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.procedureIds (daftar lama, tetap diisi) · procedureIdPerKode · procedureSidikPerKode (baru)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-procedure (2026-12-20). Payload sama
// │               (ProcedureTrait::createProcedure). Tambahan model langkah (pola ProcedureUgd): peta per
// │               kode + sidik → tindakan baru ikut terkirim, isi berubah → PUT ke id lama ("Kirim Update").
// │               Data lama (procedureIds tanpa peta) → "sudah pernah dikirim", TIDAK dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ProcedureTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Tindakan medis RI: satu Procedure per tindakan ber-ICD-9-CM. Tindakan tanpa kode dilewati. */
class ProcedureRi extends LangkahKirim
{
    use ProcedureTrait;

    private const SISTEM_ICD9CM = 'http://hl7.org/fhir/sid/icd-9-cm';

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'procedure';
    }

    public function judul(): string
    {
        return 'Tindakan (Procedure)';
    }

    public function keterangan(): string
    {
        return 'Tindakan medis (ICD-9-CM).';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['procedureIds', 'procedureIdPerKode', 'procedureSidikPerKode'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdProcedurePerKode = (array) $konteks->satuSehat('procedureIdPerKode', []);
        if ($petaIdProcedurePerKode === [] && !empty($konteks->satuSehat('procedureIds'))) {
            // Dikirim kartu Volt lama (tanpa peta per item): tak bisa dipastikan tindakan mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Tindakan sudah pernah dikirim.');
        }

        $dataKunjunganRi = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        // DPJP boleh kosong (sama dengan kartu lama): performer dihilangkan trait.
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        $tanggalMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');

        $tindakanRiList = $dataKunjunganRi['procedure'] ?? [];
        if (empty($tindakanRiList) || !is_array($tindakanRiList)) {
            throw new \DomainException('Tidak ada data tindakan (procedure) — isi tindakan ICD-9-CM di EMR Diagnosa RI.');
        }

        // Kunci item = kode ICD-9-CM (tindakan sama dua kali → akhiran #2). Item = ISIAN yang dikirim ke
        // createProcedure(), bukan entri EMR mentah — sidik hanya berubah bila yang berangkat berubah.
        $isianProcedurePerKode = [];
        $jumlahPerKunci = [];
        foreach ($tindakanRiList as $tindakanRi) {
            if (!is_array($tindakanRi)) {
                continue;
            }
            $kodeIcd9 = trim((string) ($tindakanRi['procedureId'] ?? ($tindakanRi['kodeIcd9'] ?? '')));
            if ($kodeIcd9 === '') {
                continue;
            }
            $isianProcedurePerKode[$this->kunciUnik($kodeIcd9, $jumlahPerKunci)] = [
                'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDpjp,
                'code' => $kodeIcd9, 'display' => (string) ($tindakanRi['procedureDesc'] ?? ($tindakanRi['descIcd9'] ?? '')), 'codeSystem' => self::SISTEM_ICD9CM,
                'performedDateTime' => $tanggalMasukRi->toIso8601String(),
            ];
        }
        if ($isianProcedurePerKode === []) {
            throw new \DomainException('Tindakan tanpa kode ICD-9-CM — tidak ada yang dikirim.');
        }

        $hasilPerItem = $this->kirimPerItem($petaIdProcedurePerKode, $isianProcedurePerKode,
            fn(array $isianProcedure) => (string) ($this->createProcedure($isianProcedure)['id'] ?? ''),
            fn(array $petaIdProcedurePerKode, array $sidikPerKunci) => $konteks->simpan(['procedureIdPerKode' => $petaIdProcedurePerKode,
                'procedureIds' => array_values($petaIdProcedurePerKode), 'procedureSidikPerKode' => $sidikPerKunci]),
            (array) $konteks->satuSehat('procedureSidikPerKode', []));

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Procedure (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }

            return HasilKirim::sudahTerkirim('Semua tindakan sudah terkirim.');
        }

        return HasilKirim::sukses('Tindakan berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem) . ').');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada tindakan ber-ICD-9-CM — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauTindakanRiList = [];
        foreach ((array) ($konteks->dataKunjungan['procedure'] ?? []) as $urutanTindakan => $tindakanRi) {
            if (!is_array($tindakanRi)) {
                continue;
            }
            $kodeIcd9 = trim((string) ($tindakanRi['procedureId'] ?? ($tindakanRi['kodeIcd9'] ?? '')));
            if ($kodeIcd9 === '') {
                continue;
            }
            $pratinjauTindakanRiList[] = ['label' => 'Tindakan ' . ((int) $urutanTindakan + 1), 'nilai' => $kodeIcd9,
                'ket' => (string) ($tindakanRi['procedureDesc'] ?? ($tindakanRi['descIcd9'] ?? ''))];
        }

        return $pratinjauTindakanRiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('procedureIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')] : [],
        );
    }
}

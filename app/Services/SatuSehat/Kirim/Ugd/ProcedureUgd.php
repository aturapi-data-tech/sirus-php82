<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure (ICD-9-CM)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.procedure[] (procedureId = ICD-9-CM, procedureDesc) — ditulis
// │               rm-diagnosa-ugd-actions · rjDate (performedDateTime) · drId → dr_uuid (performer)
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter UGD, bila IHS-nya ada)
// │ Urutan kirim: sesudah head-to-toe
// │ Simpan key  : satusehat.procedureIds (daftar lama, tetap diisi) · procedureIdPerKode · procedureSidikPerKode (baru)
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-procedure (2026-12-20). Payload sama
// │               (ProcedureTrait::createProcedure). Tambahan model langkah (pola ProcedureRj): peta per
// │               kode + sidik → tindakan baru ikut terkirim, isi berubah → PUT ke id lama ("Kirim Update").
// │               Data lama (procedureIds tanpa peta) → "sudah pernah dikirim", TIDAK dikirim ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ProcedureTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;

/** Tindakan medis UGD: satu Procedure per tindakan ber-ICD-9-CM. Tindakan tanpa kode dilewati. */
class ProcedureUgd extends LangkahKirim
{
    use ProcedureTrait;

    private const SISTEM_ICD9CM = 'http://hl7.org/fhir/sid/icd-9-cm';

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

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

        $dataKunjunganUgd = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Dokter boleh kosong (sama dengan kartu lama): performer dihilangkan trait.
        $ihsDokter = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd);
        $tanggalMasukUgd = $this->sumberDataUgd->tanggal((string) ($dataKunjunganUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');

        $tindakanUgdList = $dataKunjunganUgd['procedure'] ?? [];
        if (empty($tindakanUgdList) || !is_array($tindakanUgdList)) {
            throw new \DomainException('Tidak ada data tindakan ber-ICD9 di UGD.');
        }

        // Kunci item = kode ICD-9-CM (tindakan sama dua kali → akhiran #2). Item = ISIAN yang dikirim ke
        // createProcedure(), bukan entri EMR mentah — sidik hanya berubah bila yang berangkat berubah.
        $isianProcedurePerKode = [];
        $jumlahPerKunci = [];
        foreach ($tindakanUgdList as $tindakanUgd) {
            if (!is_array($tindakanUgd)) {
                continue;
            }
            $kodeIcd9 = trim((string) ($tindakanUgd['procedureId'] ?? ''));
            if ($kodeIcd9 === '') {
                continue;
            }
            $isianProcedurePerKode[$this->kunciUnik($kodeIcd9, $jumlahPerKunci)] = [
                'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDokter,
                'code' => $kodeIcd9, 'display' => (string) ($tindakanUgd['procedureDesc'] ?? ''), 'codeSystem' => self::SISTEM_ICD9CM,
                'performedDateTime' => $tanggalMasukUgd->toIso8601String(),
            ];
        }
        if ($isianProcedurePerKode === []) {
            throw new \DomainException('Tindakan tanpa kode ICD-9 — tidak ada yang dikirim.');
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
        return 'Belum ada tindakan ber-ICD-9-CM di EMR — Kirim akan ditolak.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauTindakanUgdList = [];
        foreach ($konteks->dataKunjungan['procedure'] ?? [] as $urutanTindakan => $tindakanUgd) {
            $kodeIcd9 = trim((string) ($tindakanUgd['procedureId'] ?? ''));
            if ($kodeIcd9 === '') {
                continue;
            }
            $pratinjauTindakanUgdList[] = ['label' => 'Tindakan ' . ($urutanTindakan + 1), 'nilai' => $kodeIcd9, 'ket' => (string) ($tindakanUgd['procedureDesc'] ?? '')];
        }

        return $pratinjauTindakanUgdList;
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

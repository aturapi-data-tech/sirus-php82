<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure (ICD-9-CM)
// │ Jalur       : RJ
// │ Arah data   : procedure[] (procedureId = ICD-9-CM, procedureDesc) — ditulis rm-diagnosa-rj-actions
// │ Menunjuk ke : Patient · Encounter · Practitioner (dokter, bila IHS-nya ada)
// │ Urutan kirim: sesudah head-to-toe
// │ Simpan key  : satusehat.procedureIds
// │ Dipakai oleh: kartu umum
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ProcedureTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;

/**
 * Tindakan medis RJ: satu Procedure per tindakan ber-ICD-9-CM. Sekali kirim untuk semua tindakan —
 * `procedureIds` sudah berisi → tidak dikirim lagi. Tindakan tanpa kode dilewati.
 */
class ProcedureRj extends LangkahKirim
{
    use ProcedureTrait;

    private const SISTEM_ICD9CM = 'http://hl7.org/fhir/sid/icd-9-cm';

    public function __construct(private SumberDataRj $sumberDataRj) {}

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
            // Dikirim sebelum peta per item ada: tak bisa dipastikan tindakan mana yang sudah berangkat.
            return HasilKirim::sudahTerkirim('Tindakan sudah pernah dikirim.');
        }

        $dataKunjunganRj = $konteks->dataKunjungan;
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj) ?: throw new \DomainException('Patient IHS Number kosong.');
        // Dokter boleh kosong (sama dengan kartu lama): performer dihilangkan trait.
        $ihsDokter = $this->sumberDataRj->ihsDokter($dataKunjunganRj);
        $tanggalKunjungan = $this->sumberDataRj->tanggal((string) ($dataKunjunganRj['rjDate'] ?? ''), 'Tanggal kunjungan');

        $tindakanList = $dataKunjunganRj['procedure'] ?? [];
        if (empty($tindakanList)) {
            throw new \DomainException('Tidak ada data tindakan.');
        }

        // Kunci item = kode ICD-9-CM (tindakan sama dua kali → akhiran #2). Tindakan tanpa kode dilewati.
        // Item = ISIAN YANG DIKIRIM ke createProcedure(), bukan entri EMR mentah: sidik (fitur perbarui) hanya
        // berubah bila yang berangkat ke SATUSEHAT berubah — ketProcedure/rjNo tak ikut, dokter & tanggal ikut.
        $isianPerKode = [];
        $jumlahPerKunci = [];
        foreach ($tindakanList as $tindakan) {
            $kodeIcd9 = trim((string) ($tindakan['procedureId'] ?? ''));
            if ($kodeIcd9 === '') {
                continue;
            }
            $isianPerKode[$this->kunciUnik($kodeIcd9, $jumlahPerKunci)] = [
                'patientId' => $ihsPasien, 'encounterId' => $encounterId, 'performerId' => $ihsDokter,
                'code' => $kodeIcd9, 'display' => (string) ($tindakan['procedureDesc'] ?? ''), 'codeSystem' => self::SISTEM_ICD9CM,
                'performedDateTime' => $tanggalKunjungan->toIso8601String(),
            ];
        }

        $hasilPerItem = $this->kirimPerItem($petaIdProcedurePerKode, $isianPerKode,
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
        $pratinjauTindakanList = [];
        foreach ($konteks->dataKunjungan['procedure'] ?? [] as $urutanTindakan => $tindakan) {
            $kodeIcd9 = trim((string) ($tindakan['procedureId'] ?? ''));
            if ($kodeIcd9 === '') {
                continue;
            }
            $pratinjauTindakanList[] = ['label' => 'Tindakan ' . ($urutanTindakan + 1), 'nilai' => $kodeIcd9, 'ket' => (string) ($tindakan['procedureDesc'] ?? '')];
        }

        return $pratinjauTindakanList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count($konteks->satuSehat('procedureIds', []));

        return new KeadaanKartu(
            terkirim: $jumlahTerkirim > 0,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTerkirim > 0 ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses')] : [],
        );
    }
}

<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → ServiceRequest (Surat Perintah Rawat Inap, Kemkes inpatient-admission / spri)
// │ Jalur       : UGD
// │ Arah data   : modul dokumen Surat Permintaan Rawat Inap UGD (RM-08.03) → node permintaanRawatInapUGD[]:
// │               tglPermintaan, diagnosis, indikasi, rencanaTindakan, dpjpId/dpjpName, dokterIgd/dokterIgdCode
// │               (RJ: dokterPemeriksa/dokterPemeriksaCode), signatureDate (kunci entri), finalized (TTD
// │               pasien/keluarga + dokter IGD lengkap)
// │ Menunjuk ke : Patient · Encounter · Practitioner (requester = dokter IGD yang TTD, performer = DPJP RI)
// │ Urutan kirim: sesudah rencana-tindak-lanjut
// │ Simpan key  : satusehat.permintaanRawatInapIdPerEntri · permintaanRawatInapSidikPerEntri ·
// │               permintaanRawatInapDibatalkan
// │ Dipakai oleh: kartu umum (jalur UGD) · pemicu TTD dokter IGD / hapus entri di modul dokumen UGD
// │ Catatan     : padanan PermintaanRawatInapRj (kode Kemkes diterima staging; performer WAJIB, 10377). Satu SR
// │               per entri FINAL, identifier `UGD-{rjNo}-SPRI-{signatureDate angka}`, dicari dulu sebelum POST;
// │               dibuka kunci lalu dikunci lagi → PUT (sidik); entri dihapus → PUT status `revoked`. Draft tidak
// │               dikirim. OPSIONAL — tanpa entri final = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ServiceRequestTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\IhsPetugas;
use Illuminate\Support\Facades\DB;

/** Surat Permintaan Rawat Inap UGD → satu ServiceRequest SPRI per entri yang sudah dikunci. */
class PermintaanRawatInapUgd extends LangkahKirim
{
    use ServiceRequestTrait;

    private const SISTEM_KEMKES = 'http://terminology.kemkes.go.id';

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'permintaan-rawat-inap';
    }

    public function judul(): string
    {
        return 'Permintaan Rawat Inap';
    }

    public function keterangan(): string
    {
        return 'Surat Perintah Rawat Inap (ServiceRequest SPRI), dari modul dokumen — opsional.';
    }

    /** Ber-sidik per entri; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['permintaanRawatInapIdPerEntri', 'permintaanRawatInapSidikPerEntri', 'permintaanRawatInapDibatalkan'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $petaIdSpriPerEntri = (array) $konteks->satuSehat('permintaanRawatInapIdPerEntri', []);
        $petaSpriDibatalkan = (array) $konteks->satuSehat('permintaanRawatInapDibatalkan', []);

        $entriHilangList = $this->entriTerkirimYangDihapus($dataKunjunganUgd, $petaIdSpriPerEntri, $petaSpriDibatalkan);
        $entriFinalPerKunci = $this->entriFinalPerKunci($dataKunjunganUgd);
        if ($entriFinalPerKunci === [] && $entriHilangList === []) {
            return HasilKirim::dilewati('Belum ada Surat Permintaan Rawat Inap yang dikunci (TTD lengkap) — dilewati (opsional).');
        }
        if ($this->modePeriksaPerubahan && $entriHilangList !== []) {
            $this->laporPemeriksaan(0, count($entriHilangList));
        }

        $isianSpriPerKunci = [];
        if ($entriFinalPerKunci !== []) {
            $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
            $ihsDokterUgd = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd);
            foreach ($entriFinalPerKunci as $kunciEntri => $entriSpri) {
                $isianSpriPerKunci[$kunciEntri] = $this->isianServiceRequest($konteks, $encounterId, $ihsPasien, $ihsDokterUgd, (string) $kunciEntri, $entriSpri);
            }
        }

        $hasilPerItem = $this->kirimPerItem($petaIdSpriPerEntri, $isianSpriPerKunci,
            fn(array $isianSpri) => $this->kirimSatuSpri($isianSpri),
            fn(array $petaIdSpriPerEntri, array $sidikPerKunci) => $konteks->simpan([
                'permintaanRawatInapIdPerEntri' => $petaIdSpriPerEntri, 'permintaanRawatInapSidikPerEntri' => $sidikPerKunci]),
            (array) $konteks->satuSehat('permintaanRawatInapSidikPerEntri', []));

        $jumlahDibatalkan = 0;
        foreach ($entriHilangList as $kunciEntri) {
            $this->ubahStatusServiceRequest($petaIdSpriPerEntri[$kunciEntri], 'revoked');
            $petaSpriDibatalkan[$kunciEntri] = now()->format('d/m/Y H:i:s');
            $konteks->simpan(['permintaanRawatInapDibatalkan' => $petaSpriDibatalkan]);
            $jumlahDibatalkan++;
        }

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] + $jumlahDibatalkan === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id ServiceRequest (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }

            return HasilKirim::sudahTerkirim('Semua surat permintaan rawat inap sudah terkirim.');
        }

        $pesanDibatalkan = "{$jumlahDibatalkan} surat yang dihapus dibatalkan di SATUSEHAT (revoked).";
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            return HasilKirim::sukses($pesanDibatalkan);
        }
        $pesanHasilKirimSpri = 'Surat permintaan rawat inap terkirim (' . $this->ringkasPerItem($hasilPerItem, 'surat') . ').';

        return HasilKirim::sukses($pesanHasilKirimSpri . ($jumlahDibatalkan > 0 ? ' ' . $pesanDibatalkan : ''));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Surat Permintaan Rawat Inap yang dikunci di modul dokumen (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $pratinjauPermintaanRawatInapList = [];
        foreach ($this->entriFinalPerKunci($konteks->dataKunjungan) as $entriSpri) {
            $pratinjauPermintaanRawatInapList[] = [
                'label' => 'SPRI ' . (string) ($entriSpri['tglPermintaan'] ?? ''),
                'nilai' => 'DPJP ' . ((string) ($entriSpri['dpjpName'] ?? '') ?: '-'),
                'ket' => trim((string) ($entriSpri['rencanaTindakan'] ?? '') . ' — ' . (string) ($entriSpri['diagnosis'] ?? ''), ' —'),
            ];
        }

        return $pratinjauPermintaanRawatInapList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $petaIdSpriPerEntri = (array) $konteks->satuSehat('permintaanRawatInapIdPerEntri', []);
        $petaSpriDibatalkan = (array) $konteks->satuSehat('permintaanRawatInapDibatalkan', []);
        $jumlahFinal = count($this->entriFinalPerKunci($konteks->dataKunjungan));
        $jumlahTerkirim = count(array_diff_key($petaIdSpriPerEntri, $petaSpriDibatalkan));

        $catatanList = [];
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
        }
        if ($jumlahFinal > $jumlahTerkirim) {
            $catatanList[] = KeadaanKartu::catatan(($jumlahFinal - $jumlahTerkirim) . ' surat terkunci belum terkirim', 'peringatan');
        }
        if ($petaSpriDibatalkan !== []) {
            $catatanList[] = KeadaanKartu::catatan(count($petaSpriDibatalkan) . ' dibatalkan', 'biasa');
        }

        return new KeadaanKartu(
            terkirim: $petaIdSpriPerEntri !== [] && $jumlahFinal <= $jumlahTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $petaIdSpriPerEntri !== [] ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /**
     * Entri yang dikunci (TTD pasien/keluarga + dokter IGD). Bentuk finalized sama dengan modul dokumen:
     * flag `finalized`, entri lama tanpa flag = final bila dokter IGD sudah TTD.
     *
     * @return array<string, array> signatureDate → entri
     */
    private function entriFinalPerKunci(array $dataKunjunganUgd): array
    {
        $entriFinalPerKunci = [];
        foreach ((array) ($dataKunjunganUgd['permintaanRawatInapUGD'] ?? []) as $entriSpri) {
            if (!is_array($entriSpri)) {
                continue;
            }
            $sudahFinal = array_key_exists('finalized', $entriSpri) ? (bool) $entriSpri['finalized'] : !empty($entriSpri['dokterIgd']);
            $kunciEntri = trim((string) ($entriSpri['signatureDate'] ?? ''));
            if ($sudahFinal && $kunciEntri !== '') {
                $entriFinalPerKunci[$kunciEntri] = $entriSpri;
            }
        }

        return $entriFinalPerKunci;
    }

    /**
     * Entri yang sudah punya SR di SATUSEHAT tetapi TIDAK ADA LAGI di EMR (dihapus) → dibatalkan.
     * Entri yang dibuka kuncinya (draft) masih ada → dibiarkan, nanti diperbarui saat dikunci lagi.
     *
     * @return list<string>
     */
    private function entriTerkirimYangDihapus(array $dataKunjunganUgd, array $petaIdSpriPerEntri, array $petaSpriDibatalkan): array
    {
        $kunciEntriMasihAdaList = collect((array) ($dataKunjunganUgd['permintaanRawatInapUGD'] ?? []))
            ->map(fn($entriSpri) => trim((string) ($entriSpri['signatureDate'] ?? '')))
            ->filter()
            ->all();

        return array_values(array_diff(array_keys($petaIdSpriPerEntri), $kunciEntriMasihAdaList, array_keys($petaSpriDibatalkan)));
    }

    /** Isian buildServiceRequest() satu entri — yang ikut sidik adalah yang berangkat ke SATUSEHAT. */
    private function isianServiceRequest(KonteksKirim $konteks, string $encounterId, string $ihsPasien, string $ihsDokterUgd, string $kunciEntri, array $entriSpri): array
    {
        $tglPermintaan = $this->sumberDataUgd->tanggal((string) ($entriSpri['tglPermintaan'] ?? ''), 'Tanggal permintaan rawat inap')->toIso8601String();
        // Pemohon = dokter yang menandatangani surat (IHS user) → cadangan dokter UGD kunjungan.
        $ihsDokterIgdPenandaTangan = IhsPetugas::dariKodeUser((string) ($entriSpri['dokterIgdCode'] ?? '')) ?: $ihsDokterUgd;
        if ($ihsDokterIgdPenandaTangan === '') {
            throw new \DomainException('IHS dokter IGD penanda tangan kosong — isi NIK lalu Ambil IHS di User Control, atau lengkapi dr_uuid dokter UGD.');
        }
        $namaDpjp = (string) ($entriSpri['dpjpName'] ?? '');
        $drIdDpjp = trim((string) ($entriSpri['dpjpId'] ?? ''));
        $ihsDpjp = $drIdDpjp === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drIdDpjp)->value('dr_uuid') ?? '');
        if ($ihsDpjp === '') {
            throw new \DomainException("IHS DPJP rawat inap {$namaDpjp} kosong — lengkapi dr_uuid di Master Dokter (performer wajib di SATUSEHAT).");
        }

        $diagnosisDanIndikasi = trim(implode('. ', array_filter([
            trim(preg_replace('/\s+/', ' ', (string) ($entriSpri['diagnosis'] ?? '')) ?? ''),
            filled($entriSpri['indikasi'] ?? null) ? 'Indikasi: ' . trim((string) $entriSpri['indikasi']) : '',
        ])));
        $rencanaTindakan = trim((string) ($entriSpri['rencanaTindakan'] ?? ''));

        return array_filter([
            'identifier' => ['system' => 'http://sys-ids.kemkes.go.id/servicerequest/' . config('satusehat.organization_id'),
                'value' => 'UGD-' . $konteks->noKunjungan . '-SPRI-' . preg_replace('/\D/', '', $kunciEntri)],
            'status' => 'active', 'intent' => 'original-order', 'priority' => 'routine',
            'category' => ['system' => self::SISTEM_KEMKES, 'code' => 'inpatient-admission', 'display' => 'Admisi Rawat Inap'],
            'code' => ['system' => self::SISTEM_KEMKES, 'code' => 'spri', 'display' => 'Surat Perintah Rawat Inap'],
            'codeText' => 'Rawat inap' . ($rencanaTindakan !== '' ? ' — ' . $rencanaTindakan : '') . ($namaDpjp !== '' ? " (DPJP {$namaDpjp})" : ''),
            'reasonCode' => $diagnosisDanIndikasi !== '' ? [['text' => $diagnosisDanIndikasi]] : null,
            'subject' => "Patient/{$ihsPasien}", 'encounter' => "Encounter/{$encounterId}",
            'occurrenceDateTime' => $tglPermintaan, 'authoredOn' => $tglPermintaan,
            'requester' => "Practitioner/{$ihsDokterIgdPenandaTangan}", 'requesterDisplay' => (string) ($entriSpri['dokterIgd'] ?? ''),
            'performer' => "Practitioner/{$ihsDpjp}", 'performerDisplay' => $namaDpjp,
        ], fn($nilaiIsian) => $nilaiIsian !== null);
    }

    /**
     * POST satu SR. Sudah ada di SATUSEHAT dengan identifier yang sama (kiriman terputus sebelum id tersimpan)
     * → id-nya dipulihkan, tidak POST ulang. Saat PUT (perbaruiLewat) pencarian dilewati: id sudah pasti.
     */
    private function kirimSatuSpri(array $isianSpri): string
    {
        if ($this->idPerbaruiSatuSehat === null) {
            $hasilCari = $this->makeRequest('get', '/ServiceRequest?' . http_build_query([
                'identifier' => $isianSpri['identifier']['system'] . '|' . $isianSpri['identifier']['value'],
            ]));
            $idTerdahulu = (string) ($hasilCari['entry'][0]['resource']['id'] ?? '');
            if ($idTerdahulu !== '') {
                return $idTerdahulu;
            }
        }

        return (string) ($this->postServiceRequest($isianSpri)['id'] ?? '');
    }

    /** GET → ganti status → PUT resource utuh (cara SATUSEHAT menerima pembatalan, sama dengan lab/radiologi). */
    private function ubahStatusServiceRequest(string $idServiceRequest, string $statusBaru): void
    {
        $serviceRequestTersimpan = $this->makeRequest('get', "/ServiceRequest/{$idServiceRequest}");
        if (($serviceRequestTersimpan['id'] ?? '') === '') {
            throw new \RuntimeException("ServiceRequest {$idServiceRequest} tidak ditemukan di SATUSEHAT.");
        }
        unset($serviceRequestTersimpan['meta']);
        $serviceRequestTersimpan['status'] = $statusBaru;
        $this->makeRequest('put', "/ServiceRequest/{$idServiceRequest}", $serviceRequestTersimpan);
    }
}

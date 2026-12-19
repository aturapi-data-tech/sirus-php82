<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure (category SNOMED 409073007 Education)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.edukasiPasienTerintegrasi[] (Formulir Edukasi Terintegrasi): jenis dari tujuan pertama
// │               (form.tujuan.opsi, EdukasiTerintegrasiOptions) → SNOMED + KPTL 10913; materi dari tujuan + kebutuhan +
// │               metode + nama pemberi (note); waktu = form.tglEdukasi, cadangan created_at
// │ Menunjuk ke : Patient · Encounter RI · Practitioner (performer = DPJP, boleh kosong seperti kartu lama)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.edukasiIds = [id entri => id Procedure] · edukasiSidikPerItem
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-edukasi (2026-12-20), payload sama (Playbook RI bab 21,
// │               alur Rawat Inap apikesehatan.com). Performer = DPJP: kode pemberi informasi di formulir = kode USER, bukan
// │               dr_id. OPSIONAL. Tambahan model langkah: kirimPerItem + sidik (`edukasiSidikPerItem`) → entri diedit
// │               sesudah terkirim = PUT ke id lama; entri terkirim sebelum sidik ada = patokan, tak di-PUT. Galat di tengah
// │               → yang sudah terkirim disimpan, sisa dilanjutkan pada kirim berikutnya (kartu lama: lanjut ke entri
// │               berikut dalam satu klik). Entri bertanggal kosong/tak terbaca dilewati + dilaporkan.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ProcedureTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Options\EdukasiTerintegrasiOptions;

/** Edukasi pasien RI: tiap entri Formulir Edukasi Terintegrasi jadi satu Procedure kategori Education. */
class EdukasiRi extends LangkahKirim
{
    use ProcedureTrait;

    /**
     * Tujuan edukasi (key EdukasiTerintegrasiOptions::tujuan) → jenis edukasi SNOMED, pilihan alur
     * apikesehatan.com, diverifikasi tx.fhir.org 2026-10-28. Tujuan lain → 311401005 Patient education.
     */
    private const JENIS_EDUKASI = [
        'penyakit' => ['code' => '84635008', 'display' => 'Disease process or condition education'],
        'nutrisi' => ['code' => '410177006', 'display' => 'Special diet education'],
    ];
    private const JENIS_UMUM = ['code' => '311401005', 'display' => 'Patient education'];
    private const KPTL_EDUKASI = ['system' => 'http://terminology.kemkes.go.id/CodeSystem/kptl', 'code' => '10913', 'display' => 'Edukasi Kesehatan Individu'];

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'edukasi';
    }

    public function judul(): string
    {
        return 'Edukasi Pasien';
    }

    public function keterangan(): string
    {
        return 'Formulir Edukasi Terintegrasi (Procedure), opsional.';
    }

    public function keyMilik(): array
    {
        return ['edukasiIds', 'edukasiSidikPerItem'];
    }

    /** Ber-sidik lewat kirimPerItem; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $petaIdEdukasi = (array) $konteks->satuSehat('edukasiIds', []);
        $entriEdukasiPerId = $this->entriEdukasiPerId($dataKunjunganRi);
        if ($entriEdukasiPerId === []) {
            return $petaIdEdukasi !== []
                ? HasilKirim::sudahTerkirim('Semua edukasi sudah pernah dikirim.')
                : HasilKirim::dilewati('Belum ada Formulir Edukasi Terintegrasi (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);

        // Isi item = isian yang dikirim ke builder (bahan sidik).
        $procedurePerIdEntri = [];
        $entriTanpaTanggalList = [];
        foreach ($entriEdukasiPerId as $idEntri => $entriEdukasi) {
            try {
                $tanggalEdukasi = $this->sumberDataRi->tanggal($entriEdukasi['waktu'], 'Tanggal edukasi');
            } catch (\DomainException) {
                $entriTanpaTanggalList[] = (string) $idEntri;
                continue;
            }
            $procedurePerIdEntri[$idEntri] = [
                'patientId'         => $ihsPasien,
                'encounterId'       => $encounterId,
                'code'              => $entriEdukasi['jenis']['code'],
                'display'           => $entriEdukasi['jenis']['display'],
                'codingTambahan'    => [self::KPTL_EDUKASI],
                'kategori'          => ['system' => 'http://snomed.info/sct', 'code' => '409073007', 'display' => 'Education'],
                'performedDateTime' => $tanggalEdukasi->toIso8601String(),
                'performerId'       => $ihsDpjp,
                'note'              => $entriEdukasi['materi'],
            ];
        }
        $pesanTanpaTanggal = $entriTanpaTanggalList === [] ? ''
            : ' ' . count($entriTanpaTanggalList) . ' entri dilewati — tanggal edukasi kosong/tak terbaca.';

        $hasilPerItem = $this->kirimPerItem($petaIdEdukasi, $procedurePerIdEntri,
            fn(array $procedure) => (string) ($this->createProcedure($procedure)['id'] ?? ''),
            fn(array $petaIdEdukasi, array $sidikPerKunci) => $konteks->simpan(['edukasiIds' => $petaIdEdukasi, 'edukasiSidikPerItem' => $sidikPerKunci]),
            (array) $konteks->satuSehat('edukasiSidikPerItem', []));

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Procedure edukasi (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
        }
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($procedurePerIdEntri === [] && $entriTanpaTanggalList !== []) {
                throw new \DomainException('Tidak ada entri edukasi yang bisa dikirim.' . $pesanTanpaTanggal);
            }

            return HasilKirim::sudahTerkirim('Semua edukasi sudah pernah dikirim.' . $pesanTanpaTanggal);
        }

        $pesanHasil = 'Edukasi berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'entri') . ').' . $pesanTanpaTanggal;

        return $entriTanpaTanggalList !== [] ? HasilKirim::peringatan($pesanHasil) : HasilKirim::sukses($pesanHasil);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Formulir Edukasi Terintegrasi (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $petaIdEdukasi = (array) $konteks->satuSehat('edukasiIds', []);
        $pratinjauEdukasiList = [];
        foreach ($this->entriEdukasiPerId($konteks->dataKunjungan) as $idEntri => $entriEdukasi) {
            $pratinjauEdukasiList[] = [
                'label' => $entriEdukasi['waktu'] ?: 'Edukasi',
                'nilai' => 'SNOMED ' . $entriEdukasi['jenis']['code'] . ' ' . $entriEdukasi['jenis']['display'],
                'ket' => $entriEdukasi['materi'] . (isset($petaIdEdukasi[$idEntri]) ? ' — sudah terkirim' : ' — akan dikirim'),
            ];
        }

        return $pratinjauEdukasiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('edukasiIds', []));
        $jumlahEntri = count($this->entriEdukasiPerId($konteks->dataKunjungan));
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahEntri;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahEntri} entri terkirim", 'sukses')] : [],
        );
    }

    /**
     * Entri Formulir Edukasi Terintegrasi, sama persis dengan kartu lama (kunci = id entri, cadangan `urutan-{n}`).
     *
     * @return array<string, array{jenis: array{code: string, display: string}, materi: string, waktu: string}>
     */
    private function entriEdukasiPerId(array $dataKunjunganRi): array
    {
        $labelTujuanPerOpsi = EdukasiTerintegrasiOptions::tujuan();
        $labelBagian = fn(array $bagianForm, array $labelPerOpsi) => collect((array) ($bagianForm['opsi'] ?? []))
            ->map(fn($opsi) => $labelPerOpsi[$opsi] ?? (string) $opsi)
            ->push(trim((string) ($bagianForm['lainnya'] ?? '')))->filter()->implode(', ');

        $entriEdukasiPerId = [];
        foreach (array_values((array) ($dataKunjunganRi['edukasiPasienTerintegrasi'] ?? [])) as $urutanEntri => $entriFormulir) {
            $formEdukasi = (array) ($entriFormulir['form'] ?? []);
            $tujuanList = array_values((array) ($formEdukasi['tujuan']['opsi'] ?? []));
            $kebutuhan = $labelBagian((array) ($formEdukasi['kebutuhan'] ?? []), EdukasiTerintegrasiOptions::kebutuhan());
            $metode = $labelBagian((array) ($formEdukasi['metodeMedia'] ?? []), EdukasiTerintegrasiOptions::metode());
            $materiList = array_filter([
                'Tujuan: ' . collect($tujuanList)->map(fn($opsi) => $labelTujuanPerOpsi[$opsi] ?? $opsi)
                    ->push(trim((string) ($formEdukasi['tujuan']['lainnya'] ?? '')))->filter()->implode(', '),
                $kebutuhan !== '' ? 'Kebutuhan: ' . $kebutuhan : '',
                $metode !== '' ? 'Metode: ' . $metode : '',
            ], fn($barisMateri) => $barisMateri !== '' && $barisMateri !== 'Tujuan: ');
            $pemberiEdukasi = trim((string) ($formEdukasi['pemberiInformasi']['petugasName'] ?? ($entriFormulir['created_by']['name'] ?? '')));
            $entriEdukasiPerId[(string) (($entriFormulir['id'] ?? '') ?: 'urutan-' . $urutanEntri)] = [
                'jenis' => self::JENIS_EDUKASI[$tujuanList[0] ?? ''] ?? self::JENIS_UMUM,
                'materi' => implode('. ', $materiList) . ($pemberiEdukasi !== '' ? '. Pemberi edukasi: ' . $pemberiEdukasi : ''),
                'waktu' => trim((string) ($formEdukasi['tglEdukasi'] ?? ($entriFormulir['created_at'] ?? ''))),
            ];
        }

        return $entriEdukasiPerId;
    }
}

<?php

namespace App\Services\SatuSehat\Kirim\Rj;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 8. Biaya & Klaim → Coverage
// │ Jalur       : RJ
// │ Arah data   : GET Coverage (ditulis BPJS-K) → satusehat.coverage*; TIDAK mengirim apa pun
// │ Menunjuk ke : Patient (IHS) · Organization BPJS-K (config satusehat.organisasi_bpjs)
// │ Urutan kirim: sesudah Encounter (IHS pasien dicari di sana); sebelum Account & Eligibilitas
// │ Simpan key  : coverageId, coverageNoKartu, coverageKelas, coverageJenisPeserta
// │ Dipakai oleh: kartu umum (bagian Klaim BPJS modal SATUSEHAT RJ)
// │ Catatan     : satu pasien bisa punya banyak Coverage → dicocokkan dengan nomor kartu SEP. Modul masih
// │               khusus Sandbox (ModulSandbox).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CoverageTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use Illuminate\Support\Facades\DB;

/** Ambil kepesertaan BPJS pasien RJ dari SATUSEHAT. Boleh diulang: hanya membaca, hasil lama ditimpa. */
class KepesertaanRj extends LangkahKirim
{
    use CoverageTrait;

    /** rsmst_klaimtypes.klaim_status yang ditanggung BPJS (KRONIS = obat kronis, ber-SEP). */
    private const STATUS_KLAIM_BPJS = ['BPJS', 'KRONIS'];

    public function __construct(private SumberDataRj $sumberDataRj) {}

    public function nama(): string
    {
        return 'kepesertaan';
    }

    public function judul(): string
    {
        return 'Kepesertaan BPJS (Coverage)';
    }

    public function keterangan(): string
    {
        return 'Mengambil data peserta yang ditulis BPJS di SATUSEHAT — tidak mengirim apa pun.';
    }

    public function keyMilik(): array
    {
        return ['coverageId', 'coverageNoKartu', 'coverageKelas', 'coverageJenisPeserta'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRj = $konteks->dataKunjungan;
        if (!$this->pasienBpjs($dataKunjunganRj)) {
            return HasilKirim::dilewati('Bukan pasien BPJS — kepesertaan tidak diperlukan.');
        }
        $ihsPasien = $this->sumberDataRj->ihsPasien($dataKunjunganRj)
            ?: throw new PrasyaratBelumTerkirim('IHS pasien belum ada — kirim Encounter terlebih dahulu.');
        $nomorKartu = $this->nomorKartu($dataKunjunganRj)
            ?: throw new \DomainException('Nomor kartu BPJS kosong di SEP maupun Master Pasien.');

        $coverage = $this->pilihCoverage($this->ambilCoveragePasien($ihsPasien), $nomorKartu);
        $kelas = $this->kelasCoverage($coverage, 'class');
        $jenisPeserta = $this->kelasCoverage($coverage, 'group');
        $konteks->simpan([
            'coverageId' => (string) $coverage['id'],
            'coverageNoKartu' => $nomorKartu,
            'coverageKelas' => $kelas['nilai'],
            'coverageJenisPeserta' => $jenisPeserta['nama'] ?: $jenisPeserta['nilai'],
        ]);

        $pesanBedaKelas = $this->pesanBedaKelas($konteks);

        return $pesanBedaKelas !== ''
            ? HasilKirim::peringatan("Kepesertaan BPJS ditemukan. {$pesanBedaKelas}")
            : HasilKirim::sukses('Kepesertaan BPJS ditemukan' . ($kelas['nilai'] !== '' ? " (kelas {$kelas['nilai']})." : '.'));
    }

    /**
     * Coverage BPJS yang aktif dan bernomor kartu sama; beberapa → yang terakhir diperbarui.
     * Tak ada yang cocok → pesan membedakan sebabnya, supaya petugas tahu siapa yang harus membetulkan.
     */
    private function pilihCoverage(array $coverageList, string $nomorKartu): array
    {
        $idOrganisasiBpjs = (string) config('satusehat.organisasi_bpjs');
        $coverageBpjs = collect($coverageList)->filter(fn (array $coverage) => $this->coverageMilikPenjamin($coverage, $idOrganisasiBpjs));
        if ($coverageBpjs->isEmpty()) {
            throw new \DomainException('BPJS belum menulis data kepesertaan pasien ini di SATUSEHAT.');
        }

        $coverageKartuSama = $coverageBpjs->filter(fn (array $coverage) => $this->nomorKartuCoverage($coverage, $idOrganisasiBpjs) === $nomorKartu);
        if ($coverageKartuSama->isEmpty()) {
            throw new \DomainException('Nomor kartu BPJS di SIRUS (akhiran ' . substr($nomorKartu, -4) . ') berbeda dengan data kepesertaan di SATUSEHAT — periksa nomor kartu dan NIK pasien.');
        }

        return $coverageKartuSama->where('status', 'active')
            ->sortByDesc(fn (array $coverage) => (string) ($coverage['meta']['lastUpdated'] ?? ''))
            ->first() ?? throw new \DomainException('Kepesertaan BPJS pasien ini tidak aktif di SATUSEHAT.');
    }

    private function nomorKartuCoverage(array $coverage, string $idOrganisasiBpjs): string
    {
        $nomorSubscriber = trim((string) ($coverage['subscriberId'] ?? ''));
        if ($nomorSubscriber !== '') {
            return $nomorSubscriber;
        }
        foreach ($coverage['identifier'] ?? [] as $identifier) {
            if (str_ends_with((string) ($identifier['system'] ?? ''), "/insurance-subscriber/{$idOrganisasiBpjs}")) {
                return trim((string) ($identifier['value'] ?? ''));
            }
        }

        return '';
    }

    private function pasienBpjs(array $dataDaftarPoliRJ): bool
    {
        return in_array(strtoupper(trim((string) ($dataDaftarPoliRJ['klaimStatus'] ?? ''))), self::STATUS_KLAIM_BPJS, true);
    }

    /** Nomor kartu yang dipakai SEP kunjungan ini; tanpa SEP → Master Pasien. */
    private function nomorKartu(array $dataDaftarPoliRJ): string
    {
        $nomorKartuSep = trim((string) (data_get($dataDaftarPoliRJ, 'sep.resSep.peserta.noKartu') ?: data_get($dataDaftarPoliRJ, 'sep.reqSep.request.t_sep.noKartu')));
        if ($nomorKartuSep !== '') {
            return $nomorKartuSep;
        }
        $regNo = (string) ($dataDaftarPoliRJ['regNo'] ?? '');

        return $regNo === '' ? '' : trim((string) DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('nokartu_bpjs'));
    }

    /** Hak kelas SEP ≠ kelas Coverage → kalimat peringatan; '' bila sama atau salah satunya kosong. */
    private function pesanBedaKelas(KonteksKirim $konteks): string
    {
        $kelasCoverage = trim((string) $konteks->satuSehat('coverageKelas', ''));
        $hakKelasSep = trim((string) data_get($konteks->dataKunjungan, 'sep.reqSep.request.t_sep.klsRawat.klsRawatHak'));

        return $kelasCoverage !== '' && $hakKelasSep !== '' && $kelasCoverage !== $hakKelasSep
            ? "Hak kelas berbeda: SEP {$hakKelasSep}, SATUSEHAT {$kelasCoverage}."
            : '';
    }

    public function teksPratinjauKosong(): string
    {
        return 'Bukan pasien BPJS — kepesertaan tidak diperlukan.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        if (!$this->pasienBpjs($konteks->dataKunjungan)) {
            return [];
        }
        $barisPratinjau = [['label' => 'Nomor kartu di SIRUS', 'nilai' => $this->nomorKartu($konteks->dataKunjungan) ?: 'kosong']];
        if ($konteks->satuSehat('coverageId')) {
            $barisPratinjau[] = ['label' => 'Nomor kartu di SATUSEHAT', 'nilai' => (string) $konteks->satuSehat('coverageNoKartu', '-')];
            $barisPratinjau[] = ['label' => 'Kelas', 'nilai' => (string) $konteks->satuSehat('coverageKelas', '') ?: '-'];
            $barisPratinjau[] = ['label' => 'Jenis peserta', 'nilai' => (string) $konteks->satuSehat('coverageJenisPeserta', '') ?: '-'];
            $barisPratinjau[] = ['label' => 'ID Coverage', 'nilai' => (string) $konteks->satuSehat('coverageId')];
        }

        return $barisPratinjau;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $terambil = !empty($konteks->satuSehat('coverageId'));
        $catatanList = [];
        if ($terambil) {
            $catatanList[] = KeadaanKartu::catatan('kelas ' . ($konteks->satuSehat('coverageKelas') ?: '-') . ' · ' . ($konteks->satuSehat('coverageJenisPeserta') ?: 'jenis peserta tidak tercatat'), 'sukses');
            $pesanBedaKelas = $this->pesanBedaKelas($konteks);
            if ($pesanBedaKelas !== '') {
                $catatanList[] = KeadaanKartu::catatan($pesanBedaKelas, 'peringatan');
            }
        }

        return new KeadaanKartu(
            tampil: $this->pasienBpjs($konteks->dataKunjungan),
            terkirim: $terambil,
            labelTombol: $terambil ? 'Ambil Ulang' : 'Ambil',
            catatanList: $catatanList,
        );
    }
}

<?php

namespace App\Services\SatuSehat\Kirim\Rj;

use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use Carbon\Carbon;
use App\Support\IhsPetugas;
use Illuminate\Support\Facades\DB;

/** Data Rawat Jalan untuk langkah kirim: JSON datadaftarpolirj_json + master IHS. */
final class SumberDataRj implements SumberDataKunjungan
{
    // EmrUGDTrait hanya untuk transferKeUgd() (Jam Datang di UGD tujuan).
    use EmrRJTrait, EmrUGDTrait;

    public function jalur(): string
    {
        return 'RJ';
    }

    public function baca(string $noKunjungan): array
    {
        $dataDaftarPoliRJ = $this->findDataRJ($noKunjungan);
        if (empty($dataDaftarPoliRJ['rjNo'])) {
            throw new \DomainException("Data RJ {$noKunjungan} tidak ditemukan.");
        }

        return $dataDaftarPoliRJ;
    }

    public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void
    {
        DB::transaction(function () use ($noKunjungan, $nilaiPerKey) {
            $this->lockRJRow($noKunjungan);
            $dataDaftarPoliRJ = $this->findDataRJ($noKunjungan);
            foreach ($nilaiPerKey as $keySatuSehat => $nilaiKeySatuSehat) {
                $dataDaftarPoliRJ['satusehat'][$keySatuSehat] = $nilaiKeySatuSehat;
            }
            $this->updateJsonRJ((int) $noKunjungan, $dataDaftarPoliRJ);
        });
    }

    public function ihsPasien(array $dataKunjungan): string
    {
        $regNo = (string) ($dataKunjungan['regNo'] ?? '');

        return $regNo === '' ? '' : (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    public function ihsDokter(array $dataKunjungan): string
    {
        $drId = (string) ($dataKunjungan['drId'] ?? '');

        return $drId === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_uuid') ?? '');
    }

    /**
     * PPA sisi perawat SOAP RJ = Perawat Penerima (TTD di tab Pengkajian, satu-satunya TTD perawat di SOAP RJ;
     * keputusan user 2026-12-19). IHS lewat IhsPetugas (users.myuser_ihs → master dokter bila yang TTD dokter).
     * Kosong (belum TTD / belum ber-IHS / yang TTD Admin) → cadangan IHS dokter poli, supaya kiriman tidak gagal.
     */
    public function ihsPerawatAtauDokter(array $dataKunjungan): string
    {
        $kodePerawat = (string) ($dataKunjungan['anamnesa']['pengkajianPerawatan']['perawatPenerimaCode'] ?? '');

        return IhsPetugas::dariKodeUser($kodePerawat) ?: $this->ihsDokter($dataKunjungan);
    }

    public function ihsPoli(array $dataKunjungan): string
    {
        $poliId = (string) ($dataKunjungan['poliId'] ?? '');

        return $poliId === '' ? '' : (string) (DB::table('rsmst_polis')->where('poli_id', $poliId)->value('poli_uuid') ?? '');
    }

    public function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        $teksTanggal = trim($teksTanggal);
        if ($teksTanggal === '') {
            throw new \DomainException("{$namaData} kosong — lengkapi datanya dulu (tidak diisi jam sekarang).");
        }
        try {
            return Carbon::createFromFormat('d/m/Y H:i:s', $teksTanggal);
        } catch (\Throwable) {
            try {
                // Cadangan bentuk lain (sama dengan parseDate kartu lama), mis. 'Y-m-d H:i:s'.
                return Carbon::parse($teksTanggal);
            } catch (\Throwable) {
                throw new \DomainException("{$namaData} '{$teksTanggal}' tidak terbaca — betulkan datanya dulu (tidak diisi jam sekarang).");
            }
        }
    }

    /** Jam pasien masuk ruang periksa = TaskId4 (mulai dilayani poli). */
    public function jamMasukRuang(array $dataDaftarPoliRJ): string
    {
        return trim((string) ($dataDaftarPoliRJ['taskIdPelayanan']['taskId4'] ?? ''));
    }

    /**
     * Tautan transfer kasir RJ → UGD (rstxn_ugdbiayaselamadirjs).
     *
     * @return array{noKunjunganUgd: string, jamDatang: string}|null null = pasien tidak dipindah ke UGD
     */
    public function transferKeUgd(string $noKunjungan): ?array
    {
        $noKunjunganUgd = DB::table('rstxn_ugdbiayaselamadirjs')->where('rj_no', $noKunjungan)->value('rj_no_rsugd');
        if (blank($noKunjunganUgd)) {
            return null;
        }

        // Jam tiba di IGD = akhir layanan RJ. Kasir tak menyimpan jam transfer, jadi dipakai Jam Datang
        // di Pengkajian Perawat UGD tujuan.
        $dataUGD = $this->findDataUGD((string) $noKunjunganUgd);

        return [
            'noKunjunganUgd' => (string) $noKunjunganUgd,
            'jamDatang' => trim((string) ($dataUGD['anamnesa']['pengkajianPerawatan']['jamDatang'] ?? '')),
        ];
    }
}

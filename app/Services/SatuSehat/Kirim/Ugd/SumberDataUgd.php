<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use App\Support\IhsPetugas;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Data UGD untuk langkah kirim: JSON datadaftarugd_json + master IHS. */
final class SumberDataUgd implements SumberDataKunjungan
{
    use EmrUGDTrait;

    /** Location IGD (UGD tak punya poli) — config boleh menimpa untuk sandbox. Sama dengan kartu Encounter UGD lama. */
    private const UGD_LOCATION_UUID = '7cfc8905-ed98-4077-afcd-e2c48890b765';

    public function jalur(): string
    {
        return 'UGD';
    }

    public function baca(string $noKunjungan): array
    {
        $dataDaftarUgd = $this->findDataUGD($noKunjungan);
        if (empty($dataDaftarUgd['rjNo'])) {
            throw new \DomainException("Data UGD {$noKunjungan} tidak ditemukan.");
        }

        return $dataDaftarUgd;
    }

    public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void
    {
        DB::transaction(function () use ($noKunjungan, $nilaiPerKey) {
            $this->lockUGDRow($noKunjungan);
            $dataDaftarUgd = $this->findDataUGD($noKunjungan);
            foreach ($nilaiPerKey as $keySatuSehat => $nilaiKeySatuSehat) {
                $dataDaftarUgd['satusehat'][$keySatuSehat] = $nilaiKeySatuSehat;
            }
            $this->updateJsonUGD((int) $noKunjungan, $dataDaftarUgd);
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

    /** PPA perawat lewat kode user (users.myuser_ihs) → cadangan IHS dokter UGD, supaya kiriman tidak gagal. */
    /**
     * PPA sisi perawat SOAP UGD = Perawat Penerima (TTD tab Pengkajian Perawat UGD, perawatPenerimaCode) — konsep sama
     * dengan RJ (SumberDataRj::ihsPerawatAtauDokter, keputusan user 2026-12-19/20). Belum TTD / belum ber-IHS → dokter UGD.
     */
    public function ihsPerawatPenerimaAtauDokter(array $dataKunjungan): string
    {
        return $this->ihsPerawatAtauDokter($dataKunjungan, (string) ($dataKunjungan['anamnesa']['pengkajianPerawatan']['perawatPenerimaCode'] ?? ''));
    }

    public function ihsPerawatAtauDokter(array $dataKunjungan, string $kodeUserPerawat): string
    {
        return IhsPetugas::dariKodeUser($kodeUserPerawat) ?: $this->ihsDokter($dataKunjungan);
    }

    public function ihsLokasiIgd(): string
    {
        return (string) (config('satusehat.igd_location_id') ?: self::UGD_LOCATION_UUID);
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
                return Carbon::parse($teksTanggal);
            } catch (\Throwable) {
                throw new \DomainException("{$namaData} '{$teksTanggal}' tidak terbaca — betulkan datanya dulu (tidak diisi jam sekarang).");
            }
        }
    }

    /**
     * Jam pasien tiba di IGD. Pasien pindahan RJ punya rj_date UGD yang DISALIN dari RJ (kasir tak menyimpan jam
     * transfer), jadi Jam Datang Pengkajian Perawat lebih tepat; kosong → rj_date.
     */
    public function waktuMasukUgd(array $dataDaftarUgd): Carbon
    {
        $jamDatang = trim((string) ($dataDaftarUgd['anamnesa']['pengkajianPerawatan']['jamDatang'] ?? ''));

        return $jamDatang !== ''
            ? $this->tanggal($jamDatang, 'Jam datang (Pengkajian Perawat)')
            : $this->tanggal((string) ($dataDaftarUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');
    }

    /**
     * Tautan transfer kasir UGD → RI (rstxn_ribiayaselamadugds). RI berstatus Batal ('F') dianggap tidak ada — tautan
     * lama bisa tertinggal bila RI dibatalkan lewat SIRUS lama (lihat transfer-ugd-ke-ri-actions).
     *
     * @return array{noRawatInap: string, drIdPenerima: string, namaDokterPenerima: string}|null null = tidak dipindah ke RI
     */
    public function transferKeRi(string $noKunjungan): ?array
    {
        $rowTransfer = DB::table('rstxn_ribiayaselamadugds as tr')
            ->join('rstxn_rihdrs as rh', 'rh.rihdr_no', '=', 'tr.ugd_no_rsri')
            ->leftJoin('rsmst_doctors as dr', 'dr.dr_id', '=', 'rh.dr_id')
            ->where('tr.rj_no', $noKunjungan)
            ->select('rh.rihdr_no', 'rh.ri_status', 'rh.dr_id', 'dr.dr_name')
            ->first();
        if ($rowTransfer === null || $rowTransfer->ri_status === 'F') {
            return null;
        }

        return [
            'noRawatInap' => (string) $rowTransfer->rihdr_no,
            'drIdPenerima' => (string) ($rowTransfer->dr_id ?? ''),
            'namaDokterPenerima' => (string) ($rowTransfer->dr_name ?? ''),
        ];
    }
}

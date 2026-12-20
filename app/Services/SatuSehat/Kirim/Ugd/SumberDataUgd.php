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

    /**
     * Lokasi IGD = poli UGD di rsmst_polis (satu baris tetap, poli_desc 'UGD'); env SATUSEHAT_IGD_LOCATION_ID boleh
     * override untuk sandbox. rstxn_ugdhdrs.poli_id TIDAK dipakai — kosong 85% baris dan yang terisi menunjuk poli asal
     * pasien. Dipindah dari kartu lama feat/rujukan-antar-rs (2026-12-20); UUID tetap hanya cadangan bila master kosong.
     */
    public function ihsLokasiIgd(): string
    {
        $ihsPoliUgd = (string) (DB::table('rsmst_polis')->whereRaw('UPPER(poli_desc) = ?', ['UGD'])->value('poli_uuid') ?? '');

        return (string) (config('satusehat.igd_location_id') ?: ($ihsPoliUgd ?: self::UGD_LOCATION_UUID));
    }

    /** Catat rujukan resmi (ServiceRequest) yang baru dipungut ke node `rujukanMasuk` kunjungan UGD. */
    public function catatRujukanResmi(string $noKunjungan, string $serviceRequestId, string $noRujukan): void
    {
        DB::transaction(function () use ($noKunjungan, $serviceRequestId, $noRujukan) {
            $this->lockUGDRow($noKunjungan);
            $dataDaftarUgd = $this->findDataUGD($noKunjungan);
            $dataDaftarUgd['rujukanMasuk']['serviceRequestId'] = $serviceRequestId;
            $dataDaftarUgd['rujukanMasuk']['noRujukan'] = $noRujukan;
            $this->updateJsonUGD((int) $noKunjungan, $dataDaftarUgd);
        });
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
     * Patokan "pasien datang di UGD" = rj_date (jam pendaftaran UGD) — SATU jam untuk Encounter arrived, Observation
     * kedatangan (transportasi & surat pengantar), dan tautan RJ → UGD. Dulu memakai pengkajianPerawatan.jamDatang,
     * padahal isinya jam perawat menekan TTD (now()), sehingga SATUSEHAT menerima dua "jam datang" berbeda
     * (keputusan user 2026-12-20).
     */
    public function waktuMasukUgd(array $dataDaftarUgd): Carbon
    {
        return $this->tanggal((string) ($dataDaftarUgd['rjDate'] ?? ''), 'Tanggal masuk UGD (rj_date)');
    }

    /**
     * Jam triase = TTD Screening (instrumen triase); cadangan Waktu Datang Pengkajian Perawat. Dijepit tidak lebih awal
     * dari jam datang (rj_date) — triase tidak mungkin mendahului kedatangan. '' = belum ada jam triase sama sekali.
     * Dipakai Encounter triaged dan Observation triase supaya keduanya sama.
     */
    public function waktuTriaseUgd(array $dataDaftarUgd): string
    {
        $teksJamTriase = trim((string) ($dataDaftarUgd['screening']['tanggalPelayanan'] ?? ''))
            ?: trim((string) ($dataDaftarUgd['anamnesa']['pengkajianPerawatan']['jamDatang'] ?? ''));
        if ($teksJamTriase === '') {
            return '';
        }
        $waktuDatang = $this->waktuMasukUgd($dataDaftarUgd);
        $waktuTriase = $this->tanggal($teksJamTriase, 'Jam triase');

        return ($waktuTriase->lessThan($waktuDatang) ? $waktuDatang : $waktuTriase)->toIso8601String();
    }
}

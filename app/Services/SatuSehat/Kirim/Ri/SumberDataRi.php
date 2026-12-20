<?php

namespace App\Services\SatuSehat\Kirim\Ri;

use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\Kirim\SumberDataKunjungan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data RI untuk langkah kirim: JSON datadaftarri_json + master IHS. RI masih memakai kartu Volt lama
 * (ri/satu-sehat/⚡kirim-*) untuk resource yang sudah ada; model langkah dipakai langkah BARU RI (2026-12-20:
 * persalinan, bayi baru lahir, SMPK; encounter & episode menyusul). Key `satusehat` sama dengan kartu lama.
 */
final class SumberDataRi implements SumberDataKunjungan
{
    use EmrRITrait;

    public function jalur(): string
    {
        return 'RI';
    }

    public function baca(string $noKunjungan): array
    {
        $dataDaftarRi = $this->findDataRI($noKunjungan);
        if (empty($dataDaftarRi['riHdrNo'])) {
            throw new \DomainException("Data RI {$noKunjungan} tidak ditemukan.");
        }

        return $dataDaftarRi;
    }

    public function simpanKeySatuSehat(string $noKunjungan, array $nilaiPerKey): void
    {
        DB::transaction(function () use ($noKunjungan, $nilaiPerKey) {
            $this->lockRIRow($noKunjungan);
            $dataDaftarRi = $this->findDataRI($noKunjungan);
            foreach ($nilaiPerKey as $keySatuSehat => $nilaiKeySatuSehat) {
                $dataDaftarRi['satusehat'][$keySatuSehat] = $nilaiKeySatuSehat;
            }
            $this->updateJsonRI((int) $noKunjungan, $dataDaftarRi);
        });
    }

    /** Catat rujukan resmi (ServiceRequest) yang baru dipungut ke node `rujukanMasuk` kunjungan RI. */
    public function catatRujukanResmi(string $noKunjungan, string $serviceRequestId, string $noRujukan): void
    {
        DB::transaction(function () use ($noKunjungan, $serviceRequestId, $noRujukan) {
            $this->lockRIRow($noKunjungan);
            $dataDaftarRi = $this->findDataRI($noKunjungan);
            $dataDaftarRi['rujukanMasuk']['serviceRequestId'] = $serviceRequestId;
            $dataDaftarRi['rujukanMasuk']['noRujukan'] = $noRujukan;
            $this->updateJsonRI((int) $noKunjungan, $dataDaftarRi);
        });
    }

    public function ihsPasien(array $dataKunjungan): string
    {
        $regNo = (string) ($dataKunjungan['regNo'] ?? '');

        return $regNo === '' ? '' : (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    /** DPJP rawat inap (rihdr dr_id → rsmst_doctors.dr_uuid). */
    public function ihsDokter(array $dataKunjungan): string
    {
        $drId = (string) ($dataKunjungan['drId'] ?? '');

        return $drId === '' ? '' : (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_uuid') ?? '');
    }

    /** Location kamar rawat inap (rsmst_rooms.room_uuid); kosong = kamar belum didaftarkan sebagai Location. */
    public function ihsKamar(string $roomId): string
    {
        return $roomId === '' ? '' : (string) (DB::table('rsmst_rooms')->where('room_id', $roomId)->value('room_uuid') ?? '');
    }

    /**
     * room_id untuk daftar Location UUID (kebalikan ihsKamar) — dipakai saat Encounter dipulihkan dari SATUSEHAT.
     *
     * @return list<string>
     */
    public function kamarDariLokasi(array $ihsKamarList): array
    {
        $ihsKamarList = array_values(array_filter($ihsKamarList));

        return $ihsKamarList === [] ? [] : DB::table('rsmst_rooms')->whereIn('room_uuid', $ihsKamarList)->pluck('room_id')->map(fn($roomId) => (string) $roomId)->all();
    }

    /** Jam pasien masuk kamar = start_date pindah kamar terakhir ke kamar itu (rsmst_trfrooms). Tak ada → berhenti, bukan jam sekarang. */
    public function jamMasukKamar(string $riHdrNo, string $roomId): Carbon
    {
        $jamMasukKamar = DB::table('rsmst_trfrooms')
            ->where('rihdr_no', $riHdrNo)
            ->where('room_id', $roomId)
            ->orderByDesc('start_date')
            ->value(DB::raw("to_char(start_date, 'dd/mm/yyyy hh24:mi:ss')"));
        if (blank($jamMasukKamar)) {
            throw new \DomainException("Jam masuk kamar {$roomId} tidak ditemukan di riwayat pindah kamar — tidak diisi jam sekarang.");
        }

        return Carbon::createFromFormat('d/m/Y H:i:s', (string) $jamMasukKamar);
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
}

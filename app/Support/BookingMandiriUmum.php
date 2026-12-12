<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * PENDAFTARAN MANDIRI PASIEN UMUM — booking poli RJ tanpa login, alurnya meniru Mobile JKN
 * (AntrolBPJSController::ambilantrean) tapi untuk pasien NON JKN (keputusan user 12/12/2026).
 *
 * Booking disimpan di tabel yang SAMA dengan JKN (`referensi_mobilejkn_bpjs`), ditandai
 * daftardariapp = SUMBER. Dengan begitu tiga hal otomatis sejalan dengan JKN & loket:
 * hitungan kuota dokter, urutan nomor antrean (satu deret dengan Daftar RJ), dan daftar
 * Booking RJ petugas — check-in HANYA oleh petugas di halaman itu (klaim UM, tarif umum).
 *
 * Rumus kuota, cek terdaftar, & nomor antrean SENGAJA disalin dari AntrolBPJSController
 * (bukan dipanggil) supaya API JKN yang sudah jalan tidak tersentuh. Ubah salah satu →
 * samakan yang lain.
 */
class BookingMandiriUmum
{
    public const SUMBER = 'MANDIRI-UMUM';

    /** Sama dengan $batasHari ambilantrean JKN. */
    public const HARI_MAKSIMAL = 35;

    private const HARI_INDONESIA = [
        'Sunday' => 'MINGGU',
        'Monday' => 'SENIN',
        'Tuesday' => 'SELASA',
        'Wednesday' => 'RABU',
        'Thursday' => 'KAMIS',
        'Friday' => 'JUMAT',
        'Saturday' => 'SABTU',
    ];

    public static function sekarang(): Carbon
    {
        return Carbon::now(config('app.timezone'));
    }

    /** Minimal H+1 bila ANTRIAN_DISALLOW_SAMEDAY (default true) — aturan yang sama dengan JKN. */
    public static function hariMinimal(): int
    {
        return filter_var(config('bpjs.antrian.disallow_sameday'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    public static function hariIndonesia(Carbon $tanggal): string
    {
        return self::HARI_INDONESIA[$tanggal->format('l')];
    }

    /**
     * Jadwal aktif POLI SPESIALIS yang punya kode BPJS (kode poli & dokter dipakai booking + check-in).
     * Poli umum sengaja tidak dibuka (keputusan user 12/12/2026: fokus spesialis dulu).
     */
    private static function queryJadwal()
    {
        return DB::table('scview_scpolis')
            ->whereIn('poli_id', fn($subQuery) => $subQuery->select('poli_id')->from('rsmst_polis')->where('spesialis_status', '1'))
            ->whereNotNull('kd_poli_bpjs')
            ->whereNotNull('kd_dr_bpjs')
            ->where('kuota', '>', 0);
    }

    /** Poli yang punya jadwal praktek: [kd_poli_bpjs => poli_desc]. */
    public static function poliTersedia(): array
    {
        return self::queryJadwal()
            ->select('kd_poli_bpjs', 'poli_desc')
            ->distinct()
            ->orderBy('poli_desc')
            ->get()
            ->mapWithKeys(fn($row) => [(string) $row->kd_poli_bpjs => trim((string) $row->poli_desc)])
            ->all();
    }

    /** Tanggal dalam jendela booking yang harinya punya jadwal untuk poli ini: [Y-m-d => label]. */
    public static function tanggalTersedia(string $kodePoli): array
    {
        $hariJadwal = self::queryJadwal()
            ->where('kd_poli_bpjs', $kodePoli)
            ->distinct()
            ->pluck('day_desc')
            ->map(fn($hari) => strtoupper(trim((string) $hari)))
            ->all();

        $tanggalList = [];
        $hariIni = self::sekarang()->startOfDay();
        for ($selisih = self::hariMinimal(); $selisih <= self::HARI_MAKSIMAL; $selisih++) {
            $tanggal = $hariIni->copy()->addDays($selisih);
            $hari = self::hariIndonesia($tanggal);
            if (in_array($hari, $hariJadwal, true)) {
                $tanggalList[$tanggal->format('Y-m-d')] = ucfirst(strtolower($hari)) . ', ' . $tanggal->format('d/m/Y');
            }
        }

        return $tanggalList;
    }

    public static function tanggalDalamJendela(string $tanggal): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return false;
        }

        $selisih = self::sekarang()->startOfDay()->diffInDays(Carbon::createFromFormat('Y-m-d', $tanggal, config('app.timezone'))->startOfDay(), false);

        return $selisih >= self::hariMinimal() && $selisih <= self::HARI_MAKSIMAL;
    }

    /** Jadwal dokter satu poli pada satu tanggal + sisa kuota. */
    public static function jadwalDokter(string $kodePoli, string $tanggal): Collection
    {
        if (!self::tanggalDalamJendela($tanggal)) {
            return collect();
        }

        $hari = self::hariIndonesia(Carbon::createFromFormat('Y-m-d', $tanggal, config('app.timezone')));

        return self::queryJadwal()
            ->select('kd_poli_bpjs', 'kd_dr_bpjs', 'dr_id', 'poli_id', 'poli_desc', 'dr_name', 'kuota', 'mulai_praktek', 'selesai_praktek')
            ->where('kd_poli_bpjs', $kodePoli)
            ->where('day_desc', $hari)
            ->orderBy('mulai_praktek')
            ->orderBy('dr_name')
            ->get()
            ->map(function ($row) use ($tanggal) {
                $row->jam_praktek = substr((string) $row->mulai_praktek, 0, 5) . '-' . substr((string) $row->selesai_praktek, 0, 5);
                $row->sisa_kuota = max(0, (int) $row->kuota - self::hitungKuotaTerisi((string) $row->kd_poli_bpjs, (string) $row->kd_dr_bpjs, $tanggal));

                return $row;
            });
    }

    /** Salinan AntrolBPJSController::hitungKuotaTerisi — kunjungan RJ + booking belum check-in. */
    public static function hitungKuotaTerisi(string $kodePoli, string $kodeDokter, string $tanggal): int
    {
        $jumlahRj = DB::table('rsview_rjkasir')
            ->where('kd_poli_bpjs', $kodePoli)
            ->where('kd_dr_bpjs', $kodeDokter)
            ->where('rj_status', '!=', 'F')
            ->where(DB::raw("to_char(rj_date,'yyyy-mm-dd')"), '=', $tanggal)
            ->count();

        $jumlahBooking = DB::table('referensi_mobilejkn_bpjs as bk')
            ->where('bk.kodepoli', $kodePoli)
            ->where('bk.kodedokter', $kodeDokter)
            ->where('bk.tanggalperiksa', $tanggal)
            ->where('bk.status', '!=', 'Batal')
            ->whereNotExists(fn($subQuery) => $subQuery->select(DB::raw(1))
                ->from('rstxn_rjhdrs as hd')
                ->whereColumn('hd.nobooking', 'bk.nobooking'))
            ->count();

        return $jumlahRj + $jumlahBooking;
    }

    /** Salinan AntrolBPJSController::cekSudahTerdaftarRj (non-KR, rj_status bukan F). */
    public static function sudahTerdaftarRj(string $regNo, string $drId, string $tanggal): bool
    {
        return DB::table('rstxn_rjhdrs')
            ->where('reg_no', strtoupper($regNo))
            ->where('dr_id', $drId)
            ->whereRaw("NVL(rj_status,'A') != 'F'")
            ->whereRaw("NVL(klaim_id,'UM') != 'KR'")
            ->whereRaw("to_char(rj_date,'yyyy-mm-dd') = ?", [$tanggal])
            ->exists();
    }

    /** Booking pasien yang masih menunggu check-in (status Belum, tanggal hari ini/akan datang), sumber apa pun. */
    public static function bookingAktif(string $regNo): ?object
    {
        return DB::table('referensi_mobilejkn_bpjs')
            ->where(DB::raw('UPPER(norm)'), strtoupper($regNo))
            ->where('status', 'Belum')
            ->where('tanggalperiksa', '>=', self::sekarang()->format('Y-m-d'))
            ->orderBy('tanggalperiksa')
            ->first();
    }

    /** Data tampilan bukti booking (untuk di-screenshot pasien). */
    public static function buktiBooking(string $noBooking): ?array
    {
        $row = DB::table('referensi_mobilejkn_bpjs')->where('nobooking', $noBooking)->first();
        if (!$row) {
            return null;
        }

        $tanggal = Carbon::createFromFormat('Y-m-d', (string) $row->tanggalperiksa, config('app.timezone'));

        return [
            'noBooking' => (string) $row->nobooking,
            'nomorAntrean' => (string) $row->nomorantrean,
            'tanggal' => ucfirst(strtolower(self::hariIndonesia($tanggal))) . ', ' . $tanggal->format('d/m/Y'),
            'jamPraktek' => (string) $row->jampraktek,
            'estimasi' => filled($row->estimasidilayani) ? Carbon::createFromTimestampMs((int) $row->estimasidilayani, config('app.timezone'))->format('H:i') : '',
            'poli' => (string) (DB::table('rsmst_polis')->where('kd_poli_bpjs', $row->kodepoli)->value('poli_desc') ?? $row->kodepoli),
            'dokter' => (string) (DB::table('rsmst_doctors')->where('kd_dr_bpjs', $row->kodedokter)->value('dr_name') ?? $row->kodedokter),
            'status' => (string) $row->status,
        ];
    }

    /**
     * Buat booking. Semua pengecekan diulang di dalam lock dokter+tanggal (kunci yang SAMA
     * dengan ambilantrean JKN) supaya kuota & nomor antrean tidak bentrok antar jalur.
     *
     * @throws \RuntimeException pesan siap tampil ke pasien
     */
    public static function buatBooking(object $pasien, string $kodePoli, string $kodeDokter, string $tanggal, string $jamPraktek): string
    {
        if (!self::tanggalDalamJendela($tanggal)) {
            throw new \RuntimeException('Tanggal periksa di luar jangka waktu booking.');
        }

        $jadwal = self::jadwalDokter($kodePoli, $tanggal)
            ->first(fn($row) => (string) $row->kd_dr_bpjs === $kodeDokter && $row->jam_praktek === $jamPraktek);
        if (!$jadwal) {
            throw new \RuntimeException('Jadwal dokter tidak tersedia, silakan pilih ulang.');
        }

        $pesanKuotaHabis = 'Kuota ' . trim((string) $jadwal->dr_name) . ' pada tanggal tersebut sudah penuh.';
        $noBooking = NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_BOOKING_UMUM);
        $kunciLock = 'lock:antrian:' . $jadwal->dr_id . ':' . str_replace('-', '', $tanggal);

        return Cache::lock($kunciLock, 15)->block(5, fn() => DB::transaction(function () use ($pasien, $jadwal, $kodePoli, $kodeDokter, $tanggal, $jamPraktek, $noBooking, $pesanKuotaHabis) {
            if (self::bookingAktif((string) $pasien->reg_no)) {
                throw new \RuntimeException('Anda masih punya booking yang belum check-in.');
            }

            if (self::sudahTerdaftarRj((string) $pasien->reg_no, (string) $jadwal->dr_id, $tanggal)) {
                throw new \RuntimeException('Anda sudah terdaftar di dokter tersebut pada tanggal itu.');
            }

            $terisi = self::hitungKuotaTerisi($kodePoli, $kodeDokter, $tanggal);
            if ((int) $jadwal->kuota - $terisi <= 0) {
                throw new \RuntimeException($pesanKuotaHabis);
            }
            $sisaKuota = (int) $jadwal->kuota - ($terisi + 1);

            // Satu deret nomor dengan loket & JKN (sama dengan ambilantrean / hitungNoAntrian Daftar RJ).
            $maksimalAntrianRj = (int) DB::table('rstxn_rjhdrs')
                ->where('dr_id', $jadwal->dr_id)
                ->where('poli_id', $jadwal->poli_id)
                ->whereRaw("to_char(rj_date, 'yyyy-mm-dd') = ?", [$tanggal])
                ->where('klaim_id', '!=', 'KR')
                ->max('no_antrian');
            $maksimalAntrianBooking = (int) DB::table('referensi_mobilejkn_bpjs')
                ->where('kodedokter', $kodeDokter)
                ->where('tanggalperiksa', $tanggal)
                ->selectRaw('nvl(max(to_number(angkaantrean)), 0) as maksimal')
                ->value('maksimal');
            $noAntrian = max($maksimalAntrianRj, $maksimalAntrianBooking) + 1;

            $jamMulai = substr($jamPraktek, 0, 5);
            $estimasiDilayani = Carbon::createFromFormat('Y-m-d H:i', $tanggal . ' ' . $jamMulai, config('app.timezone'))
                ->addMinutes(10 * ($noAntrian + 1))
                ->valueOf();

            DB::table('referensi_mobilejkn_bpjs')->insert([
                'nobooking' => $noBooking,
                'no_rawat' => $noBooking,
                'nomorkartu' => null,
                'nik' => (string) $pasien->nik,
                'nohp' => (string) ($pasien->phone ?? ''),
                'kodepoli' => $kodePoli,
                'pasienbaru' => 0,
                'norm' => strtoupper((string) $pasien->reg_no),
                'tanggalperiksa' => $tanggal,
                'kodedokter' => $kodeDokter,
                'jampraktek' => $jamPraktek,
                'jeniskunjungan' => '1',
                'nomorreferensi' => null,
                'nomorantrean' => $kodePoli . '-' . $noAntrian,
                'angkaantrean' => $noAntrian,
                'estimasidilayani' => $estimasiDilayani,
                'sisakuotajkn' => $sisaKuota,
                'kuotajkn' => (int) $jadwal->kuota,
                'sisakuotanonjkn' => $sisaKuota,
                'kuotanonjkn' => (int) $jadwal->kuota,
                'status' => 'Belum',
                'validasi' => '',
                'statuskirim' => 'Belum',
                'keterangan_batal' => '',
                'tanggalbooking' => self::sekarang()->format('Y-m-d H:i:s'),
                'daftardariapp' => self::SUMBER,
            ]);

            return $noBooking;
        }));
    }
}

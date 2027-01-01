<?php

namespace App\Support\Keuangan;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tutup Buku Tahunan: SATU aksi untuk kelima buku (saldo akun, stok medis & non-medis, hutang & DP
 * PBF & non-medis). Keputusan user 2027-01-01: satu kali klik, tidak per buku dan tidak per baris.
 *
 *   Proses = isi saldo awal T+1 semua buku; ditolak bila salah satunya sudah punya baris.
 *   Batal  = hapus saldo awal T+1 semua buku; ditolak bila ada saldo awal T+2.
 *
 * Keduanya satu transaksi: gagal di satu buku = tidak ada yang berubah. Hanya tabel saldo awal di
 * bukuList() yang ditulis / dihapus. Rumus tiap buku ada di TutupBukuAkun / TutupBukuStok / TutupBukuSupplier.
 */
final class TutupBukuTahunan
{
    /** Monolog memotong array > 1.000 isi; baris stok ±2.800, jadi log hapus dipecah. */
    private const BARIS_PER_LOG = 500;

    /** @return array<string, array{tabel: string, kolomTahun: string, susunBaris: callable(int): array}> */
    private static function bukuList(): array
    {
        return [
            'Saldo Akun' => [
                'tabel' => 'tktxn_saldoawalakuns', 'kolomTahun' => 'sa_year',
                'susunBaris' => fn (int $tahun) => TutupBukuAkun::barisSaldoAwal($tahun),
            ],
            'Stok Medis' => [
                'tabel' => 'tktxn_saldoawalstocks', 'kolomTahun' => 'sa_year',
                'susunBaris' => fn (int $tahun) => TutupBukuStok::barisSaldoAwal(TutupBukuStok::JENIS_MEDIS, $tahun),
            ],
            'Stok Non-Medis' => [
                'tabel' => 'tktxn_saldoawalstocksnon', 'kolomTahun' => 'sa_year',
                'susunBaris' => fn (int $tahun) => TutupBukuStok::barisSaldoAwal(TutupBukuStok::JENIS_NON_MEDIS, $tahun),
            ],
            'Hutang & DP PBF' => [
                'tabel' => 'tktxn_saldoawalhutangs', 'kolomTahun' => 'sah_year',
                'susunBaris' => fn (int $tahun) => TutupBukuSupplier::barisSaldoAwal(SaldoDpSupplier::JENIS_PBF, $tahun),
            ],
            'Hutang & DP Non-Medis' => [
                'tabel' => 'tktxn_saldoawalhutangsnon', 'kolomTahun' => 'sah_year',
                'susunBaris' => fn (int $tahun) => TutupBukuSupplier::barisSaldoAwal(SaldoDpSupplier::JENIS_NON_MEDIS, $tahun),
            ],
        ];
    }

    /** @return array<string, int> nama buku => jumlah baris saldo awal milik $tahunSaldoAwal */
    public static function jumlahPerBuku(int $tahunSaldoAwal): array
    {
        return array_map(
            fn ($buku) => DB::table($buku['tabel'])->where($buku['kolomTahun'], (string) $tahunSaldoAwal)->count(),
            self::bukuList(),
        );
    }

    /** null = boleh diproses. $jumlahSaldoAwalTahunBerikutnya = jumlahPerBuku(T+1). */
    public static function alasanTolakProses(int $tahun, array $jumlahSaldoAwalTahunBerikutnya): ?string
    {
        $bukuSudahTerisiList = array_keys(array_filter($jumlahSaldoAwalTahunBerikutnya));
        if ($bukuSudahTerisiList === []) {
            return null;
        }

        return 'Saldo awal ' . ($tahun + 1) . ' sudah ada (' . implode(', ', $bukuSudahTerisiList) . "). Batalkan dulu tutup buku {$tahun}, lalu proses ulang.";
    }

    /** null = boleh dibatalkan. $jumlahSaldoAwalDuaTahunLagi = jumlahPerBuku(T+2). */
    public static function alasanTolakBatal(int $tahun, array $jumlahSaldoAwalTahunBerikutnya, array $jumlahSaldoAwalDuaTahunLagi): ?string
    {
        if (array_sum($jumlahSaldoAwalTahunBerikutnya) === 0) {
            return "Tutup buku {$tahun} belum diproses, tidak ada yang dibatalkan.";
        }
        if (array_sum($jumlahSaldoAwalDuaTahunLagi) > 0) {
            return 'Saldo awal ' . ($tahun + 2) . ' sudah ada. Batalkan dulu tutup buku ' . ($tahun + 1) . ", baru tutup buku {$tahun}.";
        }

        return null;
    }

    /**
     * Tulis saldo awal T+1 kelima buku.
     *
     * @return array<string, int> nama buku => jumlah baris yang ditulis
     *
     * @throws \DomainException ditolak; pesannya siap tampil
     */
    public static function proses(int $tahun): array
    {
        return DB::transaction(function () use ($tahun) {
            self::kunciTabel();

            $alasanTolak = self::alasanTolakProses($tahun, self::jumlahPerBuku($tahun + 1));
            if ($alasanTolak !== null) {
                throw new \DomainException($alasanTolak);
            }

            $jumlahDitulis = [];
            foreach (self::bukuList() as $namaBuku => $buku) {
                $saldoAwalRows = $buku['susunBaris']($tahun);
                foreach (array_chunk($saldoAwalRows, 200) as $saldoAwalPotonganRows) {
                    DB::table($buku['tabel'])->insert($saldoAwalPotonganRows);
                }
                $jumlahDitulis[$namaBuku] = count($saldoAwalRows);
            }
            if (array_sum($jumlahDitulis) === 0) {
                throw new \DomainException("Tidak ada saldo maupun transaksi tahun {$tahun} untuk ditutup.");
            }

            return $jumlahDitulis;
        });
    }

    /**
     * Hapus saldo awal T+1 kelima buku. Isi baris dicatat ke log SEBELUM dihapus: satu-satunya jejak
     * koreksi manual. Log gagal = transaksi batal, tidak ada yang terhapus.
     *
     * @return array<string, int> nama buku => jumlah baris yang dihapus
     *
     * @throws \DomainException ditolak; pesannya siap tampil
     */
    public static function batal(int $tahun): array
    {
        return DB::transaction(function () use ($tahun) {
            self::kunciTabel();

            $alasanTolak = self::alasanTolakBatal($tahun, self::jumlahPerBuku($tahun + 1), self::jumlahPerBuku($tahun + 2));
            if ($alasanTolak !== null) {
                throw new \DomainException($alasanTolak);
            }

            $jumlahDihapus = [];
            foreach (self::bukuList() as $namaBuku => $buku) {
                self::catatBarisDihapus($buku['tabel'], $buku['kolomTahun'], $tahun);
                $jumlahDihapus[$namaBuku] = DB::table($buku['tabel'])->where($buku['kolomTahun'], (string) ($tahun + 1))->delete();
            }

            return $jumlahDihapus;
        });
    }

    private static function catatBarisDihapus(string $tabel, string $kolomTahun, int $tahun): void
    {
        $saldoAwalPotonganList = DB::table($tabel)->where($kolomTahun, (string) ($tahun + 1))->get()
            ->map(fn ($row) => (array) $row)->chunk(self::BARIS_PER_LOG);
        foreach ($saldoAwalPotonganList as $urutan => $saldoAwalPotonganRows) {
            Log::info('Batal tutup buku: baris saldo awal yang dihapus', [
                'tabel' => $tabel,
                'tahun_ditutup' => $tahun,
                'bagian' => ($urutan + 1) . '/' . $saldoAwalPotonganList->count(),
                'user' => auth()->user()?->myuser_code,
                'baris' => $saldoAwalPotonganRows->values()->all(),
            ]);
        }
    }

    /**
     * Kunci kelima tabel SEBELUM cek & hitung, jadi dua admin bersamaan tidak bisa sama-sama menulis.
     * lockForUpdate tidak cukup: saat baris T+1 belum ada, tidak ada yang bisa dikunci. Mode EXCLUSIVE
     * menahan penulis lain (termasuk edit Saldo Kas) sampai transaksi selesai; pembaca tetap jalan.
     */
    private static function kunciTabel(): void
    {
        try {
            foreach (self::bukuList() as $buku) {
                DB::statement("LOCK TABLE {$buku['tabel']} IN EXCLUSIVE MODE NOWAIT");
            }
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-00054')) {
                throw new \DomainException('Saldo awal sedang diubah pengguna lain. Coba lagi sebentar.', 0, $e);
            }
            throw $e;
        }
    }
}

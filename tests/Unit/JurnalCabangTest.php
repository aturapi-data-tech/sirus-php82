<?php

namespace Tests\Unit;

use App\Support\Keuangan\Jurnal;
use App\Support\Keuangan\JurnalCabang;
use PHPUnit\Framework\TestCase;

/**
 * Penjaga katalog jurnal yang dipakai bersama semua laporan SIRUS dan API SIKEU. Tanpa database:
 * yang dicek bentuk definisinya, bukan angkanya.
 */
class JurnalCabangTest extends TestCase
{
    private const KOLOM = ['sumber', 'label', 'akun', 'akunLawan', 'shift', 'tanggal', 'debit', 'kredit', 'from', 'where'];

    public function test_tiap_cabang_lengkap(): void
    {
        foreach (JurnalCabang::semua() as $nomor => $cabang) {
            $this->assertEqualsCanonicalizing(self::KOLOM, array_keys(array_diff_key($cabang, ['kunciTetap' => true])), "Kolom cabang {$nomor}");
            foreach (array_diff(self::KOLOM, ['where']) as $kolom) {
                $this->assertNotSame('', trim($cabang[$kolom]), "Cabang {$nomor} kolom {$kolom} kosong");
            }
        }
    }

    /** Binding disusun Jurnal::sqlCabang; tanda tanya di katalog akan menggeser urutannya. */
    public function test_katalog_tidak_memuat_tanda_binding(): void
    {
        foreach (JurnalCabang::semua() as $nomor => $cabang) {
            $this->assertStringNotContainsString('?', implode(' ', $cabang), "Cabang {$nomor}");
        }
    }

    /** Keputusan user 2027-01-01: jurnal membaca tabel transaksi langsung, tanpa view. */
    public function test_katalog_tidak_memuat_view(): void
    {
        foreach (JurnalCabang::semua() as $nomor => $cabang) {
            $this->assertDoesNotMatchRegularExpression('/view/i', implode(' ', $cabang), "Cabang {$nomor}");
        }
    }

    /** Dua cabang PPN penerimaan PBF pindah dari view ke tabel dengan isi baris sama; kunci SIKEU tidak boleh ikut berubah. */
    public function test_kunci_cabang_ppn_penerimaan_dipertahankan(): void
    {
        $cabangPpnList = array_filter(JurnalCabang::semua(), fn (array $cabang) => str_contains($cabang['label'], "'RCV PPN TRANSAKSI'"));

        $this->assertSame(['3a4153ed2ab5', '3feffd3645d2'], array_values(array_map(Jurnal::kunciCabang(...), $cabangPpnList)));
    }

    /** SIKEU mengenali cabang dari kuncinya, jadi dua cabang tidak boleh berkunci sama. */
    public function test_kunci_cabang_tidak_kembar(): void
    {
        $kunciList = array_map(Jurnal::kunciCabang(...), JurnalCabang::semua());

        $this->assertSame([], array_keys(array_filter(array_count_values($kunciList), fn (int $jumlah) => $jumlah > 1)));
    }

    /** Tiap cabang punya cermin: tabel & tanggal sama, akun ↔ lawan dan debit ↔ kredit bertukar. */
    public function test_tiap_cabang_punya_pasangan_debit_kredit(): void
    {
        $rapikanSql = fn (string $sql) => preg_replace('/\s+/', '', strtolower($sql));
        $sidikCabang = fn (array $cabang, bool $cermin) => implode('|', array_map($rapikanSql, [
            $cabang['from'], $cabang['tanggal'],
            $cabang[$cermin ? 'akunLawan' : 'akun'], $cabang[$cermin ? 'akun' : 'akunLawan'],
            $cabang[$cermin ? 'kredit' : 'debit'], $cabang[$cermin ? 'debit' : 'kredit'],
        ]));

        $cabangList = JurnalCabang::semua();
        $jumlahPerSidik = array_count_values(array_map(fn (array $cabang) => $sidikCabang($cabang, false), $cabangList));
        $tanpaPasangan = [];
        foreach ($cabangList as $nomor => $cabang) {
            if (($jumlahPerSidik[$sidikCabang($cabang, true)] ?? 0) !== $jumlahPerSidik[$sidikCabang($cabang, false)]) {
                $tanpaPasangan[] = "{$nomor}: {$cabang['label']}";
            }
        }

        $this->assertSame([], $tanpaPasangan);
    }

    /** Opname obat: selisih persediaan berlawanan dengan akun selisih opname; non-medis belum dijurnal. */
    public function test_opname_obat_gudang_dan_apotek_dijurnal(): void
    {
        $cabangOpnameList = array_values(array_filter(JurnalCabang::semua(), fn (array $cabang) => str_contains($cabang['from'], 'tktxn_so')));

        $this->assertSame([
            ['tktxn_sowhs a', 'conf:PGUDANG', 'conf:SELISIHOPNAME'], ['tktxn_sowhs a', 'conf:SELISIHOPNAME', 'conf:PGUDANG'],
            ['tktxn_soapts a', 'conf:PAPOTEK', 'conf:SELISIHOPNAME'], ['tktxn_soapts a', 'conf:SELISIHOPNAME', 'conf:PAPOTEK'],
        ], array_map(fn (array $cabang) => [$cabang['from'], $cabang['akun'], $cabang['akunLawan']], $cabangOpnameList));
        foreach ($cabangOpnameList as $cabang) {
            $kolomPersediaanBertambah = str_starts_with($cabang['akun'], 'conf:P') ? 'debit' : 'kredit';
            $this->assertStringContainsString('so_d', $cabang[$kolomPersediaanBertambah]);
        }
    }
}

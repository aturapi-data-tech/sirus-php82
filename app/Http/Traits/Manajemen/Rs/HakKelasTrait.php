<?php

namespace App\Http\Traits\Manajemen\Rs;

use App\Support\OracleLob;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;

/**
 * Laporan Kunjungan per Hak Kelas Rawat BPJS — SATU sumber untuk RJ, UGD, dan RI.
 * Komponen pemakai cukup mengisi konfigurasiHakKelas(); state Livewire (tab & tahun), query,
 * dan turunannya ada di sini. Tampilan ditanam di tiap halaman laporan-hak-kelas-{rj,ugd,ri}
 * (tiga salinan, disengaja — ikut pola repo: tiap jalur punya berkasnya sendiri).
 *
 * Sumber hak kelas: JSON kunjungan pada path
 *   sep.reqSep.request.t_sep.klsRawat.klsRawatHak   → '1' | '2' | '3'
 * Diisi saat pembuatan SEP (vclaim-{rj,ugd,ri}-actions) dari hak kelas peserta hasil cek
 * kepesertaan BPJS. sep.resSep.peserta.hakKelas TIDAK dipakai — di RI terbukti selalu kosong.
 *
 * Oracle di repo ini tidak punya JSON_VALUE, jadi nilainya diambil dengan INSTR + SUBSTR pada
 * CLOB (per potongan nomor kunjungan lewat OracleLob::potonganMany, bukan di query setahun penuh): cari penanda, ambil 4 karakter sesudahnya, buang tanda kutip & spasi depan, pakai
 * karakter pertama. Tahan terhadap nilai string ("1"), angka (1), maupun spasi sesudah titik dua.
 * Nilai kosong / bukan 1-2-3 digolongkan "tidak terbaca" — dilaporkan sebagai peringatan, bukan ditebak.
 *
 * Konvensi:
 *   - Pasien Kronis (klaim_id='KR') dan kunjungan batal (status F) dikeluarkan.
 *   - BPJS = klaim_status='BPJS' OR klaim_id='JM' (JKN Mobile). Hak kelas hanya dibaca untuk BPJS.
 *   - Tiap kunjungan BPJS jatuh tepat di satu kelompok:
 *       kelas 1 | kelas 2 | kelas 3 | ber-SEP tapi hak kelas tak terbaca | belum ber-SEP
 *
 * Kunci konfigurasiHakKelas():
 *   tabel, kunci (PK kunjungan), json (kolom CLOB), tanggal (kolom periode), syaratAktif (SQL, alias h),
 *   grupSelect (SQL "… as grup_id, … as grup_nama", alias h + alias join), grupJoin (callable $query),
 *   labelGrupKosong.
 * klsRawatNaik (naik_kelas) selalu ikut dihitung; hanya halaman RI yang menampilkannya.
 */
trait HakKelasTrait
{
    /**
     * Rincian waktu:
     *   - 'bulanan' → tab "Tahunan"     (1 tahun, baris per bulan)
     *   - 'tahunan' → tab "Multi-Tahun" (rentang tahun, baris per tahun)
     */
    public string $mode = 'bulanan';

    // Tanpa tipe int: kotak isian yang dikosongkan mengirim '' dan properti bertipe int melempar TypeError.
    public $filterTahun;
    public $tahunFrom;
    public $tahunTo;

    abstract protected function konfigurasiHakKelas(): array;

    /** Hook mount milik trait (konvensi Livewire: mount + NamaTrait). */
    public function mountHakKelasTrait(): void
    {
        $tahunIni = Carbon::now(config('app.timezone'))->year;
        $this->filterTahun = $tahunIni;
        $this->tahunFrom = $tahunIni - 4;
        $this->tahunTo = $tahunIni;
    }

    public function setMode(string $mode): void
    {
        if (in_array($mode, ['bulanan', 'tahunan'], true)) {
            $this->mode = $mode;
        }
    }

    /** Tahun dari kotak isian, dijepit ke rentang wajar; isian ngawur jatuh ke tahun berjalan. */
    private function tahunAman($nilai): int
    {
        $tahun = (int) $nilai;

        return $tahun >= 2000 && $tahun <= 2099 ? $tahun : Carbon::now(config('app.timezone'))->year;
    }

    /** [tahun awal, tahun akhir] periode terpilih. */
    public function rentangTahun(): array
    {
        if ($this->mode === 'bulanan') {
            $tahun = $this->tahunAman($this->filterTahun);

            return [$tahun, $tahun];
        }

        $dari = $this->tahunAman($this->tahunFrom);
        $sampai = $this->tahunAman($this->tahunTo);

        return [min($dari, $sampai), max($dari, $sampai)];
    }

    private function periodeRange(): array
    {
        [$dari, $sampai] = $this->rentangTahun();

        return [Carbon::create($dari, 1, 1)->startOfYear(), Carbon::create($sampai, 12, 31)->endOfYear()];
    }

    /* ===============================
     | SQL
     =============================== */

    /**
     * Karakter pertama nilai sebuah kunci JSON ('1', '2', …) atau NULL bila kuncinya tak ada.
     * Tanpa alias tabel: dievaluasi di OracleLob::potonganMany (per potongan nomor kunjungan).
     */
    protected function ekspresiNilaiJsonSql(string $kunciJson): string
    {
        $penanda = '"' . $kunciJson . '":';
        $geser = strlen($penanda);
        $json = $this->konfigurasiHakKelas()['json'];

        return "CASE WHEN DBMS_LOB.INSTR({$json}, '{$penanda}') > 0"
            . " THEN SUBSTR(LTRIM(REPLACE(TO_CHAR(DBMS_LOB.SUBSTR({$json}, 4, DBMS_LOB.INSTR({$json}, '{$penanda}') + {$geser})), '\"', '')), 1, 1) END";
    }

    /**
     * Satu baris per kunjungan TANPA CLOB — dipakai sebagai subquery agregat.
     * $denganGrup = true menambahkan grup_id / grup_nama (poli, dokter, atau bangsal).
     *
     * Hak kelas TIDAK diurai di sini: INSTR/SUBSTR atas CLOB di query setahun penuh jatuh ORA-01555
     * bila kunjungan lain disimpan selama pemindaian (seluruh laporan 500). Diurai terpisah per potongan
     * di kelasBpjsPerKelompok().
     */
    protected function kunjunganHakKelasQuery($start, $end, bool $denganGrup = false)
    {
        $konfigurasi = $this->konfigurasiHakKelas();
        $kolom = "h.{$konfigurasi['kunci']} as kunjungan_no, h.reg_no, h.{$konfigurasi['tanggal']} as tgl_periode, h.vno_sep, "
            . "CASE WHEN k.klaim_status='BPJS' OR h.klaim_id='JM' THEN 1 ELSE 0 END as is_bpjs";

        $query = DB::table($konfigurasi['tabel'] . ' as h')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id');

        if ($denganGrup) {
            $konfigurasi['grupJoin']($query);
            $kolom .= ', ' . $konfigurasi['grupSelect'];
        }

        return $query
            ->selectRaw($kolom)
            ->whereBetween('h.' . $konfigurasi['tanggal'], [$start, $end])
            ->where('h.klaim_id', '!=', 'KR')
            ->whereRaw($konfigurasi['syaratAktif']);
    }

    /** Kolom agregat (tanpa CLOB) yang sama untuk rekap per periode maupun per grup. */
    private function kolomAgregatHakKelas(): array
    {
        return [
            DB::raw('COUNT(DISTINCT d.kunjungan_no) as total'),
            DB::raw('COUNT(DISTINCT d.reg_no) as pasien_unik'),
            DB::raw('SUM(d.is_bpjs) as bpjs'),
            DB::raw('SUM(1 - d.is_bpjs) as non_bpjs'),
        ];
    }

    /**
     * Rincian kelas kunjungan BPJS per kelompok (periode atau grup) — hak kelas diurai dari CLOB per potongan
     * 200 nomor kunjungan (OracleLob::potonganMany). Baris yang gagal dibaca masuk "tak terbaca" (sama seperti
     * JSON tanpa hak kelas), bukan menjatuhkan laporan.
     *
     * @param  \Illuminate\Database\Query\Builder  $kunjunganSubquery  hasil kunjunganHakKelasQuery()
     * @return array<string, array{kelas1: int, kelas2: int, kelas3: int, naik_kelas: int, sep_tak_terbaca: int, belum_sep: int}>
     */
    protected function kelasBpjsPerKelompok($kunjunganSubquery, string $kelompokSql): array
    {
        $konfigurasi = $this->konfigurasiHakKelas();
        $kunjunganBpjsList = DB::query()
            ->fromSub($kunjunganSubquery, 'd')
            ->where('d.is_bpjs', 1)
            ->select(['d.kunjungan_no', 'd.vno_sep', DB::raw("{$kelompokSql} as kelompok")])
            ->get();

        $nilaiKelasPerKunjungan = OracleLob::potonganMany($konfigurasi['tabel'], $konfigurasi['kunci'], $kunjunganBpjsList->pluck('kunjungan_no')->all(), [
            'hak_kelas' => $this->ekspresiNilaiJsonSql('klsRawatHak'),
            'kelas_naik' => $this->ekspresiNilaiJsonSql('klsRawatNaik'),
        ]);

        $kelasPerKelompok = [];
        $kelasKosong = ['kelas1' => 0, 'kelas2' => 0, 'kelas3' => 0, 'naik_kelas' => 0, 'sep_tak_terbaca' => 0, 'belum_sep' => 0];
        foreach ($kunjunganBpjsList as $kunjunganBpjs) {
            $kelompok = (string) ($kunjunganBpjs->kelompok ?? '');
            $kelasPerKelompok[$kelompok] ??= $kelasKosong;
            $hakKelas = $nilaiKelasPerKunjungan[$kunjunganBpjs->kunjungan_no]['hak_kelas'] ?? '';
            $kelasNaik = $nilaiKelasPerKunjungan[$kunjunganBpjs->kunjungan_no]['kelas_naik'] ?? '';

            if (in_array($hakKelas, ['1', '2', '3'], true)) {
                $kelasPerKelompok[$kelompok]['kelas' . $hakKelas]++;
            } elseif (!empty($kunjunganBpjs->vno_sep)) {
                // Peringatan: BPJS yang hak kelasnya tidak bisa dipastikan
                $kelasPerKelompok[$kelompok]['sep_tak_terbaca']++;
            } else {
                $kelasPerKelompok[$kelompok]['belum_sep']++;
            }
            // klsRawatNaik terisi kode kelas tujuan (angka) bila peserta naik kelas atas biaya sendiri
            if ($kelasNaik >= '1' && $kelasNaik <= '9' && strlen($kelasNaik) === 1) {
                $kelasPerKelompok[$kelompok]['naik_kelas']++;
            }
        }

        return $kelasPerKelompok;
    }

    /** Tempelkan rincian kelas BPJS ke baris agregat (objek hasil query). */
    private function tempelKelasBpjs(object $rowAgregat, array $kelasBpjs): object
    {
        foreach (['kelas1', 'kelas2', 'kelas3', 'naik_kelas', 'sep_tak_terbaca', 'belum_sep'] as $namaKolom) {
            $rowAgregat->{$namaKolom} = $kelasBpjs[$namaKolom] ?? 0;
        }

        return $rowAgregat;
    }

    /** Rekap per periode — $formatPeriode 'MM' atau 'YYYY'. */
    protected function buildHakKelasAggregate($start, $end, string $formatPeriode)
    {
        $groupSql = "to_char(d.tgl_periode, '" . ($formatPeriode === 'YYYY' ? 'YYYY' : 'MM') . "')";

        $kelasBpjsPerPeriode = $this->kelasBpjsPerKelompok($this->kunjunganHakKelasQuery($start, $end), $groupSql);

        return DB::query()
            ->fromSub($this->kunjunganHakKelasQuery($start, $end), 'd')
            ->select(array_merge([DB::raw("{$groupSql} as periode")], $this->kolomAgregatHakKelas()))
            ->groupBy(DB::raw($groupSql))
            ->orderBy(DB::raw($groupSql))
            ->get()
            ->map(fn ($row) => $this->tempelKelasBpjs($row, $kelasBpjsPerPeriode[(string) $row->periode] ?? []))
            ->keyBy('periode');
    }

    /* ===============================
     | DATA LAYAR
     =============================== */

    #[Computed]
    public function rows(): array
    {
        [$start, $end] = $this->periodeRange();
        [$dari, $sampai] = $this->rentangTahun();
        $rows = [];

        if ($this->mode === 'bulanan') {
            $aggregate = $this->buildHakKelasAggregate($start, $end, 'MM');
            for ($bulan = 1; $bulan <= 12; $bulan++) {
                $kunci = str_pad((string) $bulan, 2, '0', STR_PAD_LEFT);
                $rows[] = $this->fillHakKelasRow($aggregate->get($kunci), $this->bulanLabelHakKelas($bulan));
            }

            return $rows;
        }

        $aggregate = $this->buildHakKelasAggregate($start, $end, 'YYYY');
        for ($tahun = $dari; $tahun <= $sampai; $tahun++) {
            $rows[] = $this->fillHakKelasRow($aggregate->get((string) $tahun), (string) $tahun);
        }

        return $rows;
    }

    #[Computed]
    public function totals(): array
    {
        $rows = $this->rows;
        $jumlah = fn(string $kunci) => array_sum(array_column($rows, $kunci));

        return $this->lengkapiHakKelasRow([
            'label'           => 'TOTAL',
            'total'           => $jumlah('total'),
            'pasien_unik'     => $jumlah('pasien_unik'),
            'bpjs'            => $jumlah('bpjs'),
            'non_bpjs'        => $jumlah('non_bpjs'),
            'kelas1'          => $jumlah('kelas1'),
            'kelas2'          => $jumlah('kelas2'),
            'kelas3'          => $jumlah('kelas3'),
            'naik_kelas'      => $jumlah('naik_kelas'),
            'sep_tak_terbaca' => $jumlah('sep_tak_terbaca'),
            'belum_sep'       => $jumlah('belum_sep'),
        ]);
    }

    #[Computed]
    public function pasienUnikGlobal(): int
    {
        [$start, $end] = $this->periodeRange();
        $konfigurasi = $this->konfigurasiHakKelas();

        return DB::table($konfigurasi['tabel'] . ' as h')
            ->whereBetween('h.' . $konfigurasi['tanggal'], [$start, $end])
            ->where('h.klaim_id', '!=', 'KR')
            ->whereRaw($konfigurasi['syaratAktif'])
            ->distinct()
            ->count('h.reg_no');
    }

    /** Rekap per grup (poli / dokter / bangsal), terbanyak BPJS di atas. */
    #[Computed]
    public function grupBreakdown(): array
    {
        [$start, $end] = $this->periodeRange();
        $labelKosong = (string) $this->konfigurasiHakKelas()['labelGrupKosong'];

        $kelasBpjsPerGrup = $this->kelasBpjsPerKelompok($this->kunjunganHakKelasQuery($start, $end, true), 'd.grup_id');

        return DB::query()
            ->fromSub($this->kunjunganHakKelasQuery($start, $end, true), 'd')
            ->select(array_merge(['d.grup_id', DB::raw('MAX(d.grup_nama) as grup_nama')], $this->kolomAgregatHakKelas()))
            ->groupBy('d.grup_id')
            ->get()
            ->map(fn($row) => $this->tempelKelasBpjs($row, $kelasBpjsPerGrup[(string) ($row->grup_id ?? '')] ?? []))
            ->map(fn($row) => $this->fillHakKelasRow($row, (string) ($row->grup_nama ?? $labelKosong)))
            ->sortByDesc('bpjs')
            ->values()
            ->all();
    }

    protected function fillHakKelasRow(?object $row, string $label): array
    {
        return $this->lengkapiHakKelasRow([
            'label'           => $label,
            'total'           => (int) ($row->total ?? 0),
            'pasien_unik'     => (int) ($row->pasien_unik ?? 0),
            'bpjs'            => (int) ($row->bpjs ?? 0),
            'non_bpjs'        => (int) ($row->non_bpjs ?? 0),
            'kelas1'          => (int) ($row->kelas1 ?? 0),
            'kelas2'          => (int) ($row->kelas2 ?? 0),
            'kelas3'          => (int) ($row->kelas3 ?? 0),
            'naik_kelas'      => (int) ($row->naik_kelas ?? 0),
            'sep_tak_terbaca' => (int) ($row->sep_tak_terbaca ?? 0),
            'belum_sep'       => (int) ($row->belum_sep ?? 0),
        ]);
    }

    /** Turunan: jumlah yang hak kelasnya terbaca + persentase tiap kelas TERHADAP yang terbaca. */
    protected function lengkapiHakKelasRow(array $row): array
    {
        $terbaca = $row['kelas1'] + $row['kelas2'] + $row['kelas3'];
        $persen = fn(int $jumlah) => $terbaca > 0 ? round($jumlah / $terbaca * 100, 1) : null;

        $row['terbaca'] = $terbaca;
        $row['persen1'] = $persen($row['kelas1']);
        $row['persen2'] = $persen($row['kelas2']);
        $row['persen3'] = $persen($row['kelas3']);

        return $row;
    }

    protected function bulanLabelHakKelas(int $bulan): string
    {
        return [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ][$bulan] ?? (string) $bulan;
    }
}

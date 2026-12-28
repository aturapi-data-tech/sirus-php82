<?php

namespace App\Support\Pacs;

use App\Support\NomorRadiologi;
use App\Support\OracleLob;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Worklist radiologi: order RJ/UGD/RI satu hari atau satu bulan beserta tahapnya (SATUSEHAT → gambar → DICOM Router → bacaan).
 * Order dan gambar dicocokkan lewat RADNUM_NO = Accession Number. Hanya nomor format baru yang dicocokkan:
 * nomor lama (1-3 digit) berulang di banyak pasien, jadi gambarnya bisa tertukar.
 */
class WorklistService
{
    /** sumber => [tabel order, no. detail, tabel kunjungan, no. kunjungan, kolom status, kolom JSON, awalan kunci radKirim] */
    private const SUMBER = [
        'RJ' => ['rstxn_rjrads', 'rad_dtl', 'rstxn_rjhdrs', 'rj_no', 'rj_status', 'datadaftarpolirj_json', 'rad'],
        'UGD' => ['rstxn_ugdrads', 'rad_dtl', 'rstxn_ugdhdrs', 'rj_no', 'rj_status', 'datadaftarugd_json', 'ugd-rad'],
        'RI' => ['rstxn_riradiologs', 'rirad_no', 'rstxn_rihdrs', 'rihdr_no', 'ri_status', 'datadaftarri_json', 'ri-rad'],
    ];

    private const POLA_NOMOR = 'R-______-_____';

    /**
     * @param  CarbonInterface  $sampai  batas akhir, tidak termasuk
     * @param  string  $sumber  RJ / UGD / RI, selain itu = semua
     * @param  string  $tahap  '' semua · tunggu (belum ada gambar) · kirim (gambar ada, belum diterima router)
     *                         · satusehat (diterima router, belum masuk SATUSEHAT) · baca (belum TTD-E)
     *                         · selesai (gambar masuk SATUSEHAT & TTD-E)
     */
    public function halaman(CarbonInterface $awal, CarbonInterface $sampai, string $sumber, string $tahap, string $cari, int $perHalaman): LengthAwarePaginator
    {
        $gabungan = null;
        foreach (isset(self::SUMBER[$sumber]) ? [$sumber] : array_keys(self::SUMBER) as $kode) {
            $query = $this->order($kode, $awal, $sampai);
            $gabungan = $gabungan ? $gabungan->unionAll($query) : $query;
        }

        $halaman = DB::query()->fromSub($gabungan, 't')
            ->when(trim($cari) !== '', function (Builder $query) use ($cari) {
                $pola = '%'.mb_strtoupper(trim($cari)).'%';
                $query->where(fn (Builder $query) => $query->whereRaw('UPPER(t.reg_name) LIKE ?', [$pola])
                    ->orWhereRaw('UPPER(t.reg_no) LIKE ?', [$pola])
                    ->orWhereRaw('UPPER(t.radnum_no) LIKE ?', [$pola])
                    ->orWhereRaw('UPPER(t.rad_desc) LIKE ?', [$pola]));
            })
            ->when($tahap === 'tunggu', fn (Builder $query) => $query->whereNotExists($this->gambar()))
            ->when($tahap === 'kirim', fn (Builder $query) => $query->whereExists($this->gambar())->whereNotExists($this->gambar('T')))
            ->when($tahap === 'satusehat', fn (Builder $query) => $query->whereExists($this->gambar('T', masuk: false)))
            ->when($tahap === 'baca', fn (Builder $query) => $query->whereNull('t.dr_radiologi_id'))
            ->when($tahap === 'selesai', fn (Builder $query) => $query->whereExists($this->gambar('T', masuk: true))->whereNotNull('t.dr_radiologi_id'))
            // Hari terbaru dulu; dalam satu hari CITO didahulukan, lalu yang paling lama menunggu.
            ->orderByRaw("TRUNC(t.waktu_order) DESC, CASE WHEN t.cito_status = '1' THEN 0 ELSE 1 END, t.waktu_order, t.src, t.dtl_no")
            ->paginate($perHalaman);

        $this->lengkapi(collect($halaman->items()));

        return $halaman;
    }

    /**
     * Order sejak $awal yang masih perlu difoto, untuk worklist di layar alat. Yang dilewati: sudah ada gambar atau
     * foto unggahan, sudah dibaca, kunjungan batal, dikirim ke radiologi luar, dan nomor format lama.
     */
    public function belumDifoto(CarbonInterface $awal): Collection
    {
        $gabungan = null;
        foreach (array_keys(self::SUMBER) as $kode) {
            $query = $this->order($kode, $awal, now()->addDay()->startOfDay())->whereNull('r.rad_upload_pdf_foto');
            $gabungan = $gabungan ? $gabungan->unionAll($query) : $query;
        }

        return DB::query()->fromSub($gabungan, 't')
            ->where('t.radnum_no', 'like', self::POLA_NOMOR)
            ->whereNull('t.dr_radiologi_id')
            ->whereRaw("COALESCE(t.status_kunjungan, '-') <> 'F'")
            ->whereRaw("UPPER(t.rad_desc) NOT LIKE '%LUAR%'")
            ->whereNotExists($this->gambar())
            ->get()
            ->filter(fn (object $order) => NomorRadiologi::untukAcsn($order->radnum_no) !== '' && filled($order->reg_no))
            ->values();
    }

    /**
     * Pemeriksaan Alat (nomor A..., JSON kunjungan kunci pemeriksaanAlat) yang dibuat sejak $awal dan belum difoto,
     * untuk worklist alat. RJ hanya kunjungan di $poliIdList (null = semua poli, [] = RJ dilewati), UGD hari ini/kemarin,
     * RI yang masih dirawat. Yang dilewati: batal, sudah ada gambar (di entri atau di Orthanc), sudah TTD-E, kunjungan batal.
     * Penanda "pemeriksaanAlat" di CLOB dicek per potongan (OracleLob::penandaMany), bukan DBMS_LOB.INSTR di query besar.
     *
     * @param  list<string>|null  $poliIdList
     * @return Collection<int, object{src: string, ref_no: string, nomor: string, modalitas: string, alat_id: ?int, pemeriksaan: string, klinis: string, poli_id: ?string, reg_no: string, reg_name: ?string, sex: ?string, birth_date: ?string, dr_pengirim: string, waktu_order: string}>
     */
    public function alatBelumDifoto(CarbonInterface $awal, ?array $poliIdList): Collection
    {
        $entriList = collect();
        foreach (PemeriksaanAlat::KUNJUNGAN as $jalur => $kunjunganTabel) {
            if ($jalur === 'RJ' && $poliIdList === []) {
                continue;
            }
            $tabel = $kunjunganTabel['tabel'];
            $kunci = $kunjunganTabel['kunci'];
            $query = DB::table("{$tabel} as h")
                ->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')
                ->select(["h.{$kunci} as ref_no", 'h.reg_no', 'p.reg_name', 'p.sex', 'p.birth_date']);
            if ($jalur === 'RI') {
                $query->where('h.ri_status', 'I')->addSelect(DB::raw('NULL as poli_id'));
            } else {
                $query->where('h.rj_date', '>=', $awal)
                    ->whereRaw("COALESCE(h.rj_status, '-') <> 'F'")
                    ->addSelect('h.poli_id')
                    ->when($jalur === 'RJ' && $poliIdList !== null, fn (Builder $query) => $query->whereIn('h.poli_id', $poliIdList));
            }
            $kunjunganList = $query->get()->keyBy(fn (object $kunjungan) => (string) $kunjungan->ref_no);
            if ($kunjunganList->isEmpty()) {
                continue;
            }

            $penanda = OracleLob::penandaMany($tabel, $kunci, $kunjunganList->keys()->all(),
                ['ada_alat' => "CASE WHEN DBMS_LOB.INSTR({$kunjunganTabel['json']}, '\"pemeriksaanAlat\"') > 0 THEN 1 ELSE 0 END"]);
            $noKunjunganList = collect($penanda)->filter(fn (array $nilai) => $nilai['ada_alat'] === 1)->keys()->map(fn ($no) => (string) $no)->all();
            if ($noKunjunganList === []) {
                continue;
            }

            $jsonList = OracleLob::readMany($tabel, $kunci, $noKunjunganList, $kunjunganTabel['json']);
            foreach ($noKunjunganList as $noKunjungan) {
                $kunjungan = $kunjunganList->get($noKunjungan);
                $data = json_decode((string) ($jsonList[$noKunjungan] ?? ''), true) ?: [];
                foreach ((array) ($data['pemeriksaanAlat'] ?? []) as $entri) {
                    $waktuOrder = $this->waktuOrderAlat($entri['order']['waktu'] ?? null);
                    $belumDifoto = PemeriksaanAlat::nomorAlat($entri['nomor'] ?? null) && empty($entri['batal']) && empty($entri['gambar'])
                        && empty($entri['bacaan']['ttd']) && PemeriksaanAlat::modalitas($entri) !== null;
                    if (! $kunjungan || ! $belumDifoto || ! $waktuOrder || $waktuOrder->lt($awal) || blank($kunjungan->reg_no)) {
                        continue;
                    }
                    $entriList->push((object) [
                        'src' => $jalur, 'ref_no' => $noKunjungan, 'nomor' => trim((string) $entri['nomor']),
                        'modalitas' => (string) PemeriksaanAlat::modalitas($entri), 'alat_id' => isset($entri['alatId']) ? (int) $entri['alatId'] : null,
                        'pemeriksaan' => (string) ($entri['pemeriksaan'] ?? 'Pemeriksaan Alat'),
                        'klinis' => (string) ($entri['klinis'] ?? ''), 'poli_id' => $kunjungan->poli_id !== null ? (string) $kunjungan->poli_id : null,
                        'reg_no' => (string) $kunjungan->reg_no, 'reg_name' => $kunjungan->reg_name, 'sex' => $kunjungan->sex, 'birth_date' => $kunjungan->birth_date,
                        'dr_pengirim' => (string) ($entri['order']['drPengirim'] ?? ''), 'waktu_order' => $waktuOrder->toDateTimeString(),
                    ]);
                }
            }
        }
        if ($entriList->isEmpty()) {
            return $entriList;
        }

        // Alat bisa sudah mengirim gambar walau dokter belum menekan Cek Gambar.
        $sudahAdaGambar = DB::table('rstxn_pacs_studis')->whereIn('accession_no', $entriList->pluck('nomor')->unique()->values()->all())
            ->pluck('accession_no')->map(fn ($nomor) => trim((string) $nomor))->flip();

        return $entriList->reject(fn (object $entri) => $sudahAdaGambar->has($entri->nomor))->values();
    }

    /** Waktu order entri alat ditulis 'd/m/Y H:i:s'. */
    private function waktuOrderAlat(?string $waktu): ?Carbon
    {
        try {
            return filled($waktu) ? Carbon::createFromFormat('d/m/Y H:i:s', trim($waktu)) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function order(string $kode, CarbonInterface $awal, CarbonInterface $sampai): Builder
    {
        [$tabel, $detail, $kunjungan, $noKunjungan, $status] = self::SUMBER[$kode];

        return DB::table("{$tabel} as r")
            ->join("{$kunjungan} as h", "r.{$noKunjungan}", '=', "h.{$noKunjungan}")
            ->join('rsmst_radiologis as m', 'r.rad_id', '=', 'm.rad_id')
            ->leftJoin('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')
            ->where('r.waktu_entry', '>=', $awal)
            ->where('r.waktu_entry', '<', $sampai)
            ->select([
                DB::raw("'{$kode}' as src"), "r.{$detail} as dtl_no", "r.{$noKunjungan} as ref_no", 'h.reg_no', 'p.reg_name', 'p.sex', 'p.birth_date',
                'p.address', 'm.rad_desc', 'r.radnum_no', 'r.cito_status', 'r.klinis_desc', 'r.dr_pengirim', 'r.dr_radiologi', 'r.dr_radiologi_id',
                'r.waktu_entry as waktu_order', 'r.tgl_bacaan', "h.{$status} as status_kunjungan",
            ]);
    }

    private function gambar(?string $statusRouter = null, ?bool $masuk = null): \Closure
    {
        return fn (Builder $query) => $query->selectRaw('1')->from('rstxn_pacs_studis as s')
            ->whereColumn('s.accession_no', 't.radnum_no')
            ->where('t.radnum_no', 'like', self::POLA_NOMOR)
            ->when($statusRouter, fn (Builder $query) => $query->where('s.router_status', $statusRouter))
            ->when($masuk !== null, fn (Builder $query) => $masuk ? $query->whereNotNull('s.satusehat_date') : $query->whereNull('s.satusehat_date'));
    }

    /** Tempelkan gambar & id ServiceRequest ke order di halaman aktif saja (JSON kunjungan = CLOB, mahal bila semua). */
    private function lengkapi(Collection $orderList): void
    {
        foreach ($orderList as $order) {
            $order->acsn = NomorRadiologi::untukAcsn($order->radnum_no);
            $order->studi = null;
            $order->jml_studi = 0;
            $order->satusehat = false;
        }

        $studiPerNomor = DB::table('rstxn_pacs_studis')
            ->whereIn('accession_no', $orderList->pluck('acsn')->filter()->unique()->values()->all())
            ->orderByDesc('studi_date')->get()->groupBy('accession_no');

        // Yang belum beres ditampilkan dulu, supaya tidak tertutup studi yang sudah masuk SATUSEHAT.
        $beres = fn ($studi) => $studi->router_status === 'T' && filled($studi->satusehat_date);

        foreach ($orderList->groupBy('src') as $kode => $orderSumber) {
            [, , $kunjungan, $noKunjungan, , $kolomJson, $awalan] = self::SUMBER[$kode];
            $jsonPerKunjungan = OracleLob::readMany($kunjungan, $noKunjungan, $orderSumber->pluck('ref_no')->map(fn ($no) => (string) $no)->all(), $kolomJson);

            foreach ($orderSumber as $order) {
                $studiList = $studiPerNomor->get($order->acsn, collect());
                $order->studi = $studiList->first(fn ($studi) => ! $beres($studi)) ?? $studiList->first();
                $order->jml_studi = $studiList->count();
                $radKirim = (json_decode($jsonPerKunjungan[(string) $order->ref_no] ?? '', true) ?: [])['satusehat']['radKirim'] ?? [];
                $order->satusehat = filled($radKirim["{$awalan}-{$order->ref_no}-{$order->dtl_no}"]['sr'] ?? null);
            }
        }
    }
}

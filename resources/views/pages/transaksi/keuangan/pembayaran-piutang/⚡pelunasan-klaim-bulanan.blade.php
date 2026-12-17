<?php

/**
 * Pelunasan Klaim Bulanan BPJS / Kronis + PEMBALIKNYA (batal satu proses bulanan).
 *
 * Pola SIRUS lama (terbukti di data 2026): piutang klaim sebulan ditutup SEKALIGUS — setiap nota
 * mendapat satu baris pembayaran sebesar sisanya, semua bertanggal SAMA PERSIS sampai detik, dengan
 * akun konfigurasi (BUKAN akun kas): tab RJ → GRL (4.1I1 Keuntungan Layanan BPJS), RI/UGD/Kronis →
 * GRR (5.1K6 Kerugian Pelayanan BPJS). Di detik yang SAMA ditulis satu baris Penerimaan Kas TU
 * (rstxn_tucashds, g_status 'G', rj_rj_ugd_status = RJ/UGD/RI/KRONIS, g_bulan = bulan klaim):
 * "PENCAIRAN BPJS (INAP) BULAN mm/yyyy" — kas ↔ akun yang sama, sebesar uang yang benar-benar cair.
 * Selisih tagihan RS − uang cair tertinggal sebagai saldo akun itu (rugi/untung layanan BPJS).
 *
 * Satu proses = satu "batch" = (detik yang sama + akun GRR + jalur/klaim tab). Tanpa DDL: batch
 * dikenali lagi dari detik itu, persis seperti batch Forms, sehingga batch lama Forms juga bisa
 * dibatalkan. Detik yang sudah dipakai batch lain ditolak supaya dua proses tak pernah tercampur.
 *
 * Batal batch: hapus seluruh baris batch + baris pencairannya, nota L → H. Ditolak bila ada nota
 * yang punya pembayaran lain SESUDAH batch itu (hapus dulu yang lebih baru). Hak piutang.hapusBayar,
 * tahun berjalan — sama dengan hapus per nota di jendela Riwayat.
 */

use Livewire\Component;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use App\Http\Traits\Manajemen\Rs\Tu\PiutangPasienTrait;
use App\Http\Traits\Manajemen\Rs\Tu\PiutangBayarTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;

new class extends Component {
    use PiutangPasienTrait, PiutangBayarTrait, EmrRJTrait, EmrUGDTrait, EmrRITrait;

    /** conf_id akun penutup klaim (tkacc_confacctxns): GRL = GROUPING LABA 4.1I1, GRR = GROUPING RUGI 5.1K6. */
    private const CONF_AKUN_RJ = 'GRL';
    private const CONF_AKUN_LAIN = 'GRR';

    public string $tab = 'RI';          // RJ | UGD | RI | KRONIS
    public string $bulan = '';          // mm/yyyy
    /** Nota yang TIDAK ikut (klaim pending/dispute): 'JALUR|NO' — hanya dari daftar, dihitung ulang saat proses. */
    public array $dikecualikan = [];
    /** Ringkasan untuk tampilan (jumlah, total, dikecualikan) — penulisan selalu menghitung ulang. */
    public array $ringkasan = [];

    public ?string $tanggal = null;
    public ?string $shift = null;
    public ?string $keterangan = null;
    /** Uang yang benar-benar cair dari BPJS untuk klaim bulan ini (boleh 0 bila belum / digabung jalur lain). */
    public ?int $cair = null;
    #[\Livewire\Attributes\Locked]
    public ?string $accIdKas = null;
    public ?string $namaKas = null;
    public bool $konfirmasi = false;

    /** Daftar batch tahun berjalan pada tab ini (hanya tampil). */
    public array $daftarBatch = [];

    /* ================= PELUNASAN ================= */

    #[On('klaim.openLunasBulan')]
    public function bukaLunasBulan(string $tab, string $bulan, array $dikecualikan = []): void
    {
        $this->resetForm();
        $this->tab = in_array($tab, ['RJ', 'UGD', 'RI', 'KRONIS'], true) ? $tab : 'RI';
        $this->bulan = $bulan;

        if (!$this->awalBulan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi Bulan Klaim dulu (mm/yyyy).');
            return;
        }

        $this->dikecualikan = array_values(array_filter($dikecualikan, fn($kunci) => is_string($kunci) && preg_match('/^(RJ|UGD|RI)\|\d+$/', $kunci)));
        $this->ringkasan = $this->hitungRingkasan();

        if ($this->ringkasan['jumlah'] === 0) {
            $this->dispatch('toast', type: 'info', message: 'Tidak ada nota yang akan dilunasi pada ' . $this->labelTab() . ' ' . $this->bulan . '.');
            return;
        }

        $this->tanggal = Carbon::now()->format('d/m/Y H:i:s');
        $this->shift = $this->shiftPadaJam($this->tanggal);
        $this->keterangan = '';
        $this->cair = null;
        $this->dispatch('open-modal', name: 'pelunasan-klaim-bulanan');
    }

    #[On('lov.selected.kas-pencairan-klaim')]
    public function onKasSelected(string $target, ?array $payload): void
    {
        $this->accIdKas = $payload['acc_id'] ?? null;
        $this->namaKas = $payload['acc_name'] ?? null;
        $this->konfirmasi = false;
    }

    public function updatedCair(): void
    {
        $this->konfirmasi = false;
        $this->resetErrorBag('cair');
    }

    public function updatedTanggal(?string $value): void
    {
        $this->konfirmasi = false;
        if ($value) {
            $this->shift = $this->shiftPadaJam($value) ?? $this->shift;
        }
    }

    public function setTanggalSekarang(): void
    {
        $this->tanggal = Carbon::now()->format('d/m/Y H:i:s');
        $this->shift = $this->shiftPadaJam($this->tanggal);
        $this->konfirmasi = false;
    }

    protected function rules(): array
    {
        return [
            'tanggal' => 'required|date_format:d/m/Y H:i:s',
            'shift' => 'required|in:1,2,3',
            'keterangan' => 'nullable|string|max:150',
            'cair' => 'required|integer|min:0',
            'accIdKas' => 'required_unless:cair,0|nullable|string|exists:acmst_accounts,acc_id',
        ];
    }

    protected function messages(): array
    {
        return [
            'tanggal.required' => ':attribute wajib diisi.',
            'tanggal.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mm:ss.',
            'shift.required' => ':attribute belum dipilih.',
            'shift.in' => ':attribute tidak valid.',
            'keterangan.max' => ':attribute maksimal 150 karakter.',
            'cair.required' => 'Isi uang yang cair dari BPJS (0 bila belum cair).',
            'cair.min' => ':attribute tidak boleh minus.',
            'cair.integer' => ':attribute harus angka bulat.',
            'accIdKas.required_unless' => 'Pilih akun kas penerima uang cair.',
            'accIdKas.exists' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'cair' => 'Uang cair',
            'tanggal' => 'Tanggal pelunasan',
            'shift' => 'Shift',
            'keterangan' => 'Keterangan',
            'accIdKas' => 'Akun kas',
        ];
    }

    public function siapkanKonfirmasi(): void
    {
        $this->validate();

        if (!$this->akunKlaim()) {
            $this->dispatch('toast', type: 'error', message: 'Akun konfigurasi ' . $this->confAkun() . ' (penutup piutang klaim) belum diisi di konfigurasi akun.');
            return;
        }
        if ($this->detikSudahDipakai($this->tanggal)) {
            $this->addError('tanggal', 'Detik ini sudah dipakai proses pelunasan lain — ubah jam/detiknya supaya kedua proses tidak tercampur.');
            return;
        }

        $this->ringkasan = $this->hitungRingkasan();
        $this->konfirmasi = true;
    }

    public function batalKonfirmasi(): void
    {
        $this->konfirmasi = false;
    }

    public function prosesLunas(): void
    {
        Gate::authorize('piutang.bayar');
        $this->konfirmasi = false;
        $this->validate();

        $akun = $this->akunKlaim();
        $empId = auth()->user()->emp_id ?? null;
        if (!$akun || !$empId) {
            $this->dispatch('toast', type: 'error', message: !$akun ? 'Akun konfigurasi ' . $this->confAkun() . ' belum diisi.' : 'EMP ID belum diisi di profil user. Hubungi administrator.');
            return;
        }

        @set_time_limit(600);
        $tanggalDb = "to_date('{$this->tanggal}','dd/mm/yyyy hh24:mi:ss')";
        $shift = (string) $this->shift;

        try {
            $hasil = DB::transaction(function () use ($akun, $empId, $tanggalDb, $shift) {
                if ($this->detikSudahDipakai($this->tanggal)) {
                    throw new \RuntimeException('Detik ' . $this->tanggal . ' sudah dipakai proses pelunasan lain — ubah jam/detiknya.');
                }

                $items = $this->notaIkut();
                if (empty($items)) {
                    throw new \RuntimeException('Tidak ada nota yang akan dilunasi.');
                }

                foreach ($items as $item) {
                    match ($item['jalur']) {
                        'RJ' => $this->lockRJRow((int) $item['no']),
                        'UGD' => $this->lockUGDRow((int) $item['no']),
                        'RI' => $this->lockRIRow((int) $item['no']),
                    };
                }

                // Sisa dihitung ulang SETELAH baris dikunci — angka layar tak pernah dipakai menulis.
                $baris = $this->piutangBanyakTransaksi($items)->filter(fn($row) => (int) $row->sisa > 0);
                $catatanTambahan = filled($this->keterangan) ? ' — ' . $this->keterangan : '';
                $total = 0;

                foreach ($baris as $row) {
                    $nominal = (int) $row->sisa;
                    $catatan = 'Pelunasan klaim ' . $this->labelTab() . ' ' . $this->bulan . ': Rp '
                        . number_format($nominal, 0, ',', '.') . ' (LUNAS, akun ' . $akun . ')' . $catatanTambahan;

                    match ($row->jalur) {
                        'RJ' => $this->simpanBayarRj((int) $row->no_transaksi, $nominal, $empId, $tanggalDb, $shift, true, $catatan, $akun),
                        'UGD' => $this->simpanBayarUgd((int) $row->no_transaksi, $nominal, $empId, $tanggalDb, $shift, true, $catatan, $akun),
                        'RI' => $this->simpanBayarRi((int) $row->no_transaksi, $nominal, $empId, $tanggalDb, $shift, true, $catatan, $akun),
                    };
                    $total += $nominal;
                }

                // Uang yang cair → satu baris Penerimaan Kas TU di detik yang sama (format Forms, g_status 'G').
                $cair = (int) $this->cair;
                if ($cair > 0) {
                    DB::table('rstxn_tucashds')->insert([
                        'tucashk_no' => DB::selectOne('SELECT tucashd_seq.NEXTVAL AS val FROM dual')->val,
                        'tucashk_date' => DB::raw($tanggalDb),
                        // Kolom VARCHAR2 Latin-1: tanda '—' jadi '¿' → pemisah ASCII.
                        'tucashk_desc' => mb_substr($this->uraianPencairan() . (filled($this->keterangan) ? ' - ' . $this->keterangan : ''), 0, 100),
                        'tucashk_nominal' => $cair,
                        'acc_id' => $akun,
                        'acc_id_kas' => $this->accIdKas,
                        'emp_id' => $empId,
                        'shift' => $shift,
                        'tucashk_status' => 'L',
                        'g_status' => 'G',
                        'rj_rj_ugd_status' => $this->tab,
                        'g_bulan' => $this->bulan,
                    ]);
                }

                return ['jumlah' => $baris->count(), 'total' => $total, 'cair' => $cair];
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return;
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memproses pelunasan: ' . $e->getMessage());
            return;
        }

        Log::info('Pelunasan klaim bulanan', [
            'tab' => $this->tab, 'bulan' => $this->bulan, 'tanggal' => $this->tanggal, 'shift' => $shift,
            'akun' => $akun, 'jumlah' => $hasil['jumlah'], 'total' => $hasil['total'],
            'cair' => $hasil['cair'], 'kas' => $this->accIdKas,
            'dikecualikan' => $this->dikecualikan, 'keterangan' => $this->keterangan,
            'user' => auth()->user()?->myuser_code,
        ]);

        $selisih = $hasil['cair'] - $hasil['total'];
        $this->dispatch('toast', type: 'success', message: $hasil['jumlah'] . ' nota ' . $this->labelTab() . ' ' . $this->bulan
            . ' dilunasi (tagihan Rp ' . number_format($hasil['total']) . '), uang cair Rp ' . number_format($hasil['cair'])
            . ' — ' . ($selisih < 0 ? 'rugi' : 'untung') . ' Rp ' . number_format(abs($selisih)) . ' (akun ' . $akun . ').');
        $this->tutup();
        $this->dispatch('piutang.paid');
    }

    /* ================= PEMBALIK: BATAL SATU PROSES ================= */

    #[On('klaim.openRiwayatBatch')]
    public function bukaRiwayatBatch(string $tab): void
    {
        $this->resetForm();
        $this->tab = in_array($tab, ['RJ', 'UGD', 'RI', 'KRONIS'], true) ? $tab : 'RI';
        $this->daftarBatch = $this->ambilDaftarBatch();
        $this->dispatch('open-modal', name: 'riwayat-pelunasan-klaim');
    }

    public function batalBatch(string $tanggal): void
    {
        Gate::authorize('piutang.hapusBayar');

        try {
            $waktu = Carbon::createFromFormat('d/m/Y H:i:s', $tanggal);
        } catch (\Throwable) {
            $this->dispatch('toast', type: 'error', message: 'Tanggal batch tidak valid.');
            return;
        }
        if ($waktu->year !== (int) now()->year) {
            $this->dispatch('toast', type: 'error', message: 'Hanya pelunasan tahun berjalan yang boleh dibatalkan.');
            return;
        }

        $akun = $this->akunKlaim();
        @set_time_limit(600);

        try {
            $hasil = DB::transaction(function () use ($tanggal, $akun) {
                $perJalur = $this->barisBatch($tanggal, $akun);
                if (collect($perJalur)->flatten(1)->isEmpty()) {
                    throw new \RuntimeException('Batch ' . $tanggal . ' tidak ditemukan (mungkin sudah dibatalkan).');
                }

                $peta = $this->petaTabel();
                $terhalang = [];

                foreach ($perJalur as $jalur => $baris) {
                    [$tabel, $kolomId, $kolomNo, $kolomTgl] = $peta[$jalur];
                    $daftarNo = collect($baris)->pluck('no')->unique()->values()->all();

                    foreach ($daftarNo as $no) {
                        match ($jalur) {
                            'RJ' => $this->lockRJRow((int) $no),
                            'UGD' => $this->lockUGDRow((int) $no),
                            'RI' => $this->lockRIRow((int) $no),
                        };
                    }

                    // Nota yang menerima pembayaran lain SESUDAH batch ini → tolak (hapus yang lebih baru dulu).
                    foreach (array_chunk($daftarNo, 900) as $potongan) {
                        $lebihBaru = DB::table($tabel)
                            ->whereIn($kolomNo, $potongan)
                            ->whereRaw("{$kolomTgl} > to_date(?, 'dd/mm/yyyy hh24:mi:ss')", [$tanggal])
                            ->distinct()
                            ->pluck($kolomNo)
                            ->all();
                        foreach ($lebihBaru as $no) {
                            $terhalang[] = $jalur . ' ' . $no;
                        }
                    }
                }

                if (!empty($terhalang)) {
                    throw new \RuntimeException(count($terhalang) . ' nota sudah punya pembayaran lain sesudah batch ini ('
                        . implode(', ', array_slice($terhalang, 0, 8)) . (count($terhalang) > 8 ? ', …' : '')
                        . '). Hapus pembayaran yang lebih baru dulu lewat tombol Riwayat.');
                }

                $jumlahNota = 0;
                $total = 0;

                foreach ($perJalur as $jalur => $baris) {
                    [$tabel, $kolomId, $kolomNo] = $peta[$jalur];
                    $nominalPerNota = collect($baris)->groupBy('no')->map(fn($grup) => (int) $grup->sum('nominal'));

                    foreach (array_chunk(collect($baris)->pluck('id')->all(), 900) as $potongan) {
                        DB::table($tabel)->whereIn($kolomId, $potongan)->delete();
                    }

                    foreach ($nominalPerNota as $no => $nominal) {
                        match ($jalur) {
                            'RJ' => DB::table('rstxn_rjhdrs')->where('rj_no', $no)->where('txn_status', 'L')->update(['txn_status' => 'H']),
                            'UGD' => DB::table('rstxn_ugdhdrs')->where('rj_no', $no)->where('txn_status', 'L')->update(['txn_status' => 'H']),
                            'RI' => DB::table('rstxn_rihdrs')->where('rihdr_no', $no)->update(['status_pulang' => 'H']),
                        };

                        $catatan = 'Batal pelunasan klaim bulanan ' . $tanggal . ': Rp ' . number_format($nominal, 0, ',', '.') . ' (akun ' . $akun . ') — salah proses';
                        match ($jalur) {
                            'RJ' => $this->appendAdminLogRJ((int) $no, $catatan),
                            'UGD' => $this->appendAdminLogUGD((int) $no, $catatan),
                            'RI' => $this->appendAdminLogRI((int) $no, $catatan),
                        };

                        $jumlahNota++;
                        $total += $nominal;
                    }
                }

                $cair = (int) DB::table('rstxn_tucashds')->where('g_status', 'G')->where('rj_rj_ugd_status', $this->tab)
                    ->whereRaw("tucashk_date = to_date(?, 'dd/mm/yyyy hh24:mi:ss')", [$tanggal])->sum('tucashk_nominal');
                DB::table('rstxn_tucashds')->where('g_status', 'G')->where('rj_rj_ugd_status', $this->tab)
                    ->whereRaw("tucashk_date = to_date(?, 'dd/mm/yyyy hh24:mi:ss')", [$tanggal])->delete();

                return ['jumlah' => $jumlahNota, 'total' => $total, 'cair' => $cair];
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return;
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membatalkan pelunasan: ' . $e->getMessage());
            return;
        }

        Log::info('Batal pelunasan klaim bulanan', [
            'tab' => $this->tab, 'tanggal' => $tanggal, 'akun' => $akun,
            'jumlah' => $hasil['jumlah'], 'total' => $hasil['total'], 'cair' => $hasil['cair'], 'user' => auth()->user()?->myuser_code,
        ]);

        $this->daftarBatch = $this->ambilDaftarBatch();
        $this->dispatch('piutang.paid');
        $this->dispatch('toast', type: 'success', message: 'Pelunasan ' . $tanggal . ' dibatalkan — ' . $hasil['jumlah']
            . ' nota (Rp ' . number_format($hasil['total']) . ') kembali menjadi piutang'
            . ($hasil['cair'] > 0 ? ', pencairan Rp ' . number_format($hasil['cair']) . ' di Penerimaan Kas TU ikut dihapus.' : '.'));
    }

    public function tutupRiwayatBatch(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'riwayat-pelunasan-klaim');
    }

    public function tutup(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'pelunasan-klaim-bulanan');
    }

    /* ================= DATA ================= */

    protected function petaTabel(): array
    {
        return [
            'RJ' => ['rstxn_rjcashins', 'rjc_dtl', 'rj_no', 'rjc_date', 'rjc_nominal', 'rstxn_rjhdrs', 'rj_no'],
            'UGD' => ['rstxn_ugdcashins', 'rjc_dtl', 'rj_no', 'rjc_date', 'rjc_nominal', 'rstxn_ugdhdrs', 'rj_no'],
            'RI' => ['rstxn_ripaymentpdtls', 'ripay_no', 'rihdr_no', 'ripay_date', 'ripay_bayar', 'rstxn_rihdrs', 'rihdr_no'],
        ];
    }

    /** Jalur yang tercakup tab: KRONIS lintas jalur. */
    protected function jalurTab(): array
    {
        return $this->tab === 'KRONIS' ? ['RJ', 'UGD', 'RI'] : [$this->tab];
    }

    /** Syarat klaim (literal, alias h & k) — sama dengan applyPiutangKlaim. */
    protected function syaratKlaim(): string
    {
        return $this->tab === 'KRONIS'
            ? "k.klaim_status = 'KRONIS'"
            : "(k.klaim_status = 'BPJS' OR h.klaim_id = 'JM')";
    }

    /**
     * Baris pembayaran milik satu batch: akun GRR + detik sama + klaim tab (+ RI: sesudah pulang).
     * @return array<string, array<int, array{id:int, no:int, nominal:int}>>
     */
    protected function barisBatch(string $tanggal, ?string $akun): array
    {
        $hasil = [];
        if (!$akun) {
            return $hasil;
        }

        foreach ($this->jalurTab() as $jalur) {
            [$tabel, $kolomId, $kolomNo, $kolomTgl, $kolomNominal, $tabelHdr, $pkHdr] = $this->petaTabel()[$jalur];

            $hasil[$jalur] = DB::table("{$tabel} as c")
                ->join("{$tabelHdr} as h", "h.{$pkHdr}", '=', "c.{$kolomNo}")
                ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
                ->where('c.acc_id', $akun)
                ->whereRaw("c.{$kolomTgl} = to_date(?, 'dd/mm/yyyy hh24:mi:ss')", [$tanggal])
                ->whereRaw($this->syaratKlaim())
                ->when($jalur === 'RI', fn($query) => $query->whereRaw('c.ripay_date > h.exit_date'))
                ->get([DB::raw("c.{$kolomId} as id"), DB::raw("c.{$kolomNo} as no"), DB::raw("NVL(c.{$kolomNominal},0) as nominal")])
                ->map(fn($row) => ['id' => (int) $row->id, 'no' => (int) $row->no, 'nominal' => (int) round((float) $row->nominal)])
                ->all();
        }

        return $hasil;
    }

    /** Batch pelunasan tahun berjalan pada tab ini, terbaru di atas (gabungan lintas jalur per detik). */
    protected function ambilDaftarBatch(): array
    {
        $akun = $this->akunKlaim();
        if (!$akun) {
            return [];
        }

        $kumpulan = [];
        foreach ($this->jalurTab() as $jalur) {
            [$tabel, , $kolomNo, $kolomTgl, $kolomNominal, $tabelHdr, $pkHdr] = $this->petaTabel()[$jalur];

            $rows = DB::table("{$tabel} as c")
                ->join("{$tabelHdr} as h", "h.{$pkHdr}", '=', "c.{$kolomNo}")
                ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
                ->leftJoin('immst_employers as e', 'e.emp_id', '=', 'c.emp_id')
                ->where('c.acc_id', $akun)
                ->whereRaw("c.{$kolomTgl} >= TRUNC(SYSDATE,'YYYY')")
                ->whereRaw($this->syaratKlaim())
                ->when($jalur === 'RI', fn($query) => $query->whereRaw('c.ripay_date > h.exit_date'))
                ->groupBy(DB::raw("to_char(c.{$kolomTgl},'dd/mm/yyyy hh24:mi:ss')"))
                ->get([
                    DB::raw("to_char(c.{$kolomTgl},'dd/mm/yyyy hh24:mi:ss') as tgl"),
                    DB::raw("COUNT(DISTINCT c.{$kolomNo}) as jumlah"),
                    DB::raw("NVL(SUM(c.{$kolomNominal}),0) as total"),
                    DB::raw('MAX(e.emp_name) as petugas'),
                    DB::raw('MAX(c.shift) as shift'),
                ]);

            foreach ($rows as $row) {
                $kunci = (string) $row->tgl;
                $kumpulan[$kunci] ??= ['tgl' => $kunci, 'jumlah' => 0, 'total' => 0, 'jalur' => [], 'petugas' => '', 'shift' => ''];
                $kumpulan[$kunci]['jumlah'] += (int) $row->jumlah;
                $kumpulan[$kunci]['total'] += (int) round((float) $row->total);
                $kumpulan[$kunci]['jalur'][] = $jalur . ' ' . (int) $row->jumlah;
                $kumpulan[$kunci]['petugas'] = $kumpulan[$kunci]['petugas'] ?: (string) ($row->petugas ?? '');
                $kumpulan[$kunci]['shift'] = $kumpulan[$kunci]['shift'] ?: (string) ($row->shift ?? '');
            }
        }

        $cairPerDetik = DB::table('rstxn_tucashds')
            ->where('g_status', 'G')->where('rj_rj_ugd_status', $this->tab)
            ->whereRaw("tucashk_date >= TRUNC(SYSDATE,'YYYY')")
            ->groupBy(DB::raw("to_char(tucashk_date,'dd/mm/yyyy hh24:mi:ss')"))
            ->get([DB::raw("to_char(tucashk_date,'dd/mm/yyyy hh24:mi:ss') as t"), DB::raw('NVL(SUM(tucashk_nominal),0) as v')])
            ->pluck('v', 't');

        $bolehBatal = (bool) auth()->user()?->can('piutang.hapusBayar');

        return collect($kumpulan)
            ->map(fn($batch) => $batch + ['cair' => (int) round((float) ($cairPerDetik[$batch['tgl']] ?? 0))])
            ->sortByDesc(fn($batch) => Carbon::createFromFormat('d/m/Y H:i:s', $batch['tgl'])->timestamp)
            ->map(fn($batch) => $batch + ['boleh' => $bolehBatal])
            ->values()
            ->all();
    }

    /** Nota piutang bulan & tab ini yang ikut dilunasi (semua halaman, minus yang dikecualikan). */
    protected function notaIkut(): array
    {
        $kecuali = array_flip($this->dikecualikan);
        $items = [];
        foreach ($this->piutangSemuaBaris($this->awalBulan(), $this->akhirBulan(), $this->jalurAktif(), $this->klaimAktif(), '') as $row) {
            if (!isset($kecuali[$row->jalur . '|' . $row->no_transaksi])) {
                $items[] = ['jalur' => (string) $row->jalur, 'no' => (string) $row->no_transaksi];
            }
        }

        return $items;
    }

    protected function hitungRingkasan(): array
    {
        $kecuali = array_flip($this->dikecualikan);
        $ringkasan = ['jumlah' => 0, 'total' => 0, 'jumlahKecuali' => 0, 'totalKecuali' => 0];

        foreach ($this->piutangSemuaBaris($this->awalBulan(), $this->akhirBulan(), $this->jalurAktif(), $this->klaimAktif(), '') as $row) {
            $bagian = isset($kecuali[$row->jalur . '|' . $row->no_transaksi]) ? 'Kecuali' : '';
            $ringkasan['jumlah' . $bagian]++;
            $ringkasan['total' . $bagian] += (int) $row->sisa;
        }

        return $ringkasan;
    }

    /** Ada baris akun GRR di detik ini (jalur mana pun) → detik sudah jadi milik batch lain. */
    protected function detikSudahDipakai(?string $tanggal): bool
    {
        if (!$tanggal) {
            return false;
        }

        $daftarAkun = DB::table('tkacc_confacctxns')->whereIn('conf_id', [self::CONF_AKUN_RJ, self::CONF_AKUN_LAIN])
            ->pluck('acc_id')->map(fn($akun) => trim((string) $akun))->filter()->all();

        foreach ($this->petaTabel() as [$tabel, , , $kolomTgl]) {
            if (DB::table($tabel)->whereIn('acc_id', $daftarAkun ?: ['-'])->whereRaw("{$kolomTgl} = to_date(?, 'dd/mm/yyyy hh24:mi:ss')", [$tanggal])->exists()) {
                return true;
            }
        }

        return DB::table('rstxn_tucashds')->where('g_status', 'G')->where('rj_rj_ugd_status', $this->tab)
            ->whereRaw("tucashk_date = to_date(?, 'dd/mm/yyyy hh24:mi:ss')", [$tanggal])->exists();
    }

    /** RJ ditutup ke GRL (pola kasir/Forms BPJS RJ), jalur lain ke GRR. */
    protected function confAkun(): string
    {
        return $this->tab === 'RJ' ? self::CONF_AKUN_RJ : self::CONF_AKUN_LAIN;
    }

    protected function akunKlaim(): ?string
    {
        $akun = DB::table('tkacc_confacctxns')->where('conf_id', $this->confAkun())->value('acc_id');

        return filled($akun) ? trim((string) $akun) : null;
    }

    /** Uraian baris pencairan — sama persis dengan Forms. */
    protected function uraianPencairan(): string
    {
        return match ($this->tab) {
            'KRONIS' => 'PENCAIRAN KRONIS (RJ) BULAN ' . $this->bulan,
            'RI' => 'PENCAIRAN BPJS (INAP) BULAN ' . $this->bulan,
            default => 'PENCAIRAN BPJS (' . $this->tab . ') BULAN ' . $this->bulan,
        };
    }

    public function namaAkunKlaim(): string
    {
        $akun = $this->akunKlaim();

        return $akun ? $akun . ' ' . (DB::table('acmst_accounts')->where('acc_id', $akun)->value('acc_name') ?? '') : '-';
    }

    protected function jalurAktif(): string
    {
        return $this->tab === 'KRONIS' ? '' : $this->tab;
    }

    protected function klaimAktif(): string
    {
        return $this->tab === 'KRONIS' ? 'KRONIS' : 'BPJS';
    }

    protected function labelTab(): string
    {
        return ['RJ' => 'BPJS Rawat Jalan', 'UGD' => 'BPJS UGD', 'RI' => 'BPJS Rawat Inap', 'KRONIS' => 'Obat Kronis'][$this->tab] ?? $this->tab;
    }

    protected function awalBulan(): ?Carbon
    {
        try {
            return Carbon::createFromFormat('!m/Y', $this->bulan)->startOfMonth();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function akhirBulan(): ?Carbon
    {
        return $this->awalBulan()?->copy()->endOfMonth();
    }

    protected function shiftPadaJam(string $tanggal): ?string
    {
        try {
            $jam = Carbon::createFromFormat('d/m/Y H:i:s', $tanggal)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }

        $shift = DB::table('rstxn_shiftctls')
            ->whereNotNull('shift_start')
            ->whereNotNull('shift_end')
            ->whereRaw('? BETWEEN shift_start AND shift_end', [$jam])
            ->value('shift');

        return $shift !== null ? (string) $shift : null;
    }

    protected function resetForm(): void
    {
        $this->reset(['dikecualikan', 'ringkasan', 'tanggal', 'shift', 'keterangan', 'cair', 'accIdKas', 'namaKas', 'konfirmasi', 'daftarBatch']);
        $this->resetValidation();
    }
};
?>

<div>
    {{-- ============ PELUNASAN KLAIM BULANAN ============ --}}
    <x-modal name="pelunasan-klaim-bulanan" size="2xl" focusable>
        <div class="flex flex-col">
            <x-modul-dokumen.header judul="Lunaskan Klaim Bulanan" tutup="tutup"
                ikon="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z">
                Semua nota belum lunas bulan ini (semua halaman) ditutup sekaligus ke akun klaim — bukan akun kas.
                <x-slot:badge>
                    <x-badge variant="info">{{ $this->labelTab() }} · {{ $bulan }}</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            @if (!empty($ringkasan))
                <div class="px-6 py-5 space-y-4">
                    <div class="grid grid-cols-2 gap-3">
                        <div class="px-4 py-3 border rounded-xl bg-brand-green/5 border-brand-green/25 dark:bg-brand-lime/10 dark:border-brand-lime/25">
                            <div class="text-xs font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Dilunasi {{ number_format($ringkasan['jumlah'], 0, ',', '.') }} nota</div>
                            <div class="mt-1 text-2xl font-bold text-brand-green dark:text-brand-lime">Rp {{ number_format($ringkasan['total'], 0, ',', '.') }}</div>
                        </div>
                        <div class="px-4 py-3 border rounded-xl bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-700">
                            <div class="text-xs font-semibold tracking-wide uppercase text-muted dark:text-gray-400">Dikecualikan {{ number_format($ringkasan['jumlahKecuali'], 0, ',', '.') }} nota</div>
                            <div class="mt-1 text-lg font-semibold text-body dark:text-gray-300">Rp {{ number_format($ringkasan['totalKecuali'], 0, ',', '.') }}</div>
                            <div class="text-xs text-muted dark:text-gray-400">pending / dispute — tetap piutang</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-12">
                        <div class="sm:col-span-8">
                            <x-input-label value="Tanggal Pelunasan" :required="true" />
                            <div class="flex items-center gap-2 mt-1">
                                <x-text-input type="text" wire:model.live.debounce.500ms="tanggal" placeholder="dd/mm/yyyy hh:mm:ss"
                                    class="w-full text-sm" :error="$errors->has('tanggal')" />
                                <x-now-button wire:click.prevent="setTanggalSekarang" />
                            </div>
                            <x-input-error :messages="$errors->get('tanggal')" class="mt-1" />
                        </div>
                        <div class="sm:col-span-4">
                            <x-input-label value="Shift" :required="true" />
                            <x-select-input wire:model="shift" class="w-full mt-1" :error="$errors->has('shift')">
                                <option value="">-- Shift --</option>
                                <option value="1">Shift 1</option>
                                <option value="2">Shift 2</option>
                                <option value="3">Shift 3</option>
                            </x-select-input>
                            <x-input-error :messages="$errors->get('shift')" class="mt-1" />
                        </div>
                        <div class="sm:col-span-5">
                            <x-input-label value="Uang Cair dari BPJS (Rp)" :required="true" />
                            <x-text-input-number wire:model="cair" class="w-full mt-1" :error="$errors->has('cair')" />
                            <x-input-error :messages="$errors->get('cair')" class="mt-1" />
                        </div>
                        <div class="sm:col-span-7">
                            <livewire:lov.kas.lov-kas target="kas-pencairan-klaim" tipe="" label="Akun Kas Penerima"
                                wire:key="lov-kas-pencairan-klaim-{{ $tab }}-{{ $bulan }}" />
                            <x-input-error :messages="$errors->get('accIdKas')" class="mt-1" />
                        </div>
                        @if ($cair !== null)
                            @php $selisih = (int) $cair - (int) $ringkasan['total']; @endphp
                            <div class="sm:col-span-12 flex flex-wrap items-center gap-x-6 gap-y-1 px-4 py-2 text-sm border rounded-xl border-hairline bg-canvas dark:bg-gray-900 dark:border-gray-700">
                                <span class="text-muted dark:text-gray-400">Tagihan <strong class="text-ink dark:text-gray-100">Rp {{ number_format($ringkasan['total'], 0, ',', '.') }}</strong></span>
                                <span class="text-muted dark:text-gray-400">Cair <strong class="text-ink dark:text-gray-100">Rp {{ number_format((int) $cair, 0, ',', '.') }}</strong></span>
                                <span class="{{ $selisih < 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-400' }}">
                                    Selisih <strong>{{ $selisih < 0 ? 'rugi' : 'untung' }} Rp {{ number_format(abs($selisih), 0, ',', '.') }}</strong>
                                </span>
                            </div>
                        @endif
                        <div class="sm:col-span-12">
                            <x-input-label value="Keterangan (No. FPK / Berita Acara)" />
                            <x-text-input type="text" wire:model="keterangan" maxlength="150" class="w-full mt-1 text-sm"
                                placeholder="mis. FPK 0123/2026" :error="$errors->has('keterangan')" />
                            <x-input-error :messages="$errors->get('keterangan')" class="mt-1" />
                        </div>
                    </div>

                    <div class="px-4 py-3 text-sm border rounded-xl bg-surface-soft border-hairline text-body dark:bg-gray-800 dark:border-gray-700 dark:text-gray-300">
                        Akun penutup: <strong class="text-ink dark:text-gray-100">{{ $this->namaAkunKlaim() }}</strong> (konfigurasi, tidak bisa diubah di sini).
                        Uang cair ikut tercatat otomatis di <strong>Penerimaan Kas TU</strong> dengan akun yang sama — selisihnya menjadi untung/rugi layanan BPJS.
                    </div>
                </div>

                <div class="flex justify-end gap-2 px-6 py-4 border-t bg-surface-soft border-hairline dark:bg-gray-800/50 dark:border-gray-700">
                    <x-secondary-button type="button" wire:click="tutup"><x-ikon nama="batal" /> Batal</x-secondary-button>
                    @can('piutang.bayar')
                        <x-primary-button type="button" wire:click="siapkanKonfirmasi" wire:loading.attr="disabled" wire:target="siapkanKonfirmasi">
                            <x-ikon nama="proses" /> Lunaskan {{ number_format($ringkasan['jumlah'], 0, ',', '.') }} Nota
                        </x-primary-button>
                    @endcan
                </div>
            @endif

            @if ($konfirmasi)
                <div class="fixed inset-0 z-[70] flex items-center justify-center p-4 bg-gray-900/50"
                    x-data x-init="$nextTick(() => $refs.btnYaLunas?.focus())">
                    <div class="w-full max-w-lg overflow-hidden border shadow-xl bg-canvas rounded-2xl border-hairline dark:bg-gray-900 dark:border-gray-700">
                        <div class="px-5 py-4 border-b border-hairline dark:border-gray-700">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-100">Konfirmasi Pelunasan Klaim</h3>
                        </div>
                        <div class="px-5 py-4 space-y-2 text-sm text-body dark:text-gray-300">
                            <p>
                                <strong>{{ number_format($ringkasan['jumlah'], 0, ',', '.') }} nota</strong> {{ $this->labelTab() }} {{ $bulan }}
                                senilai <strong>Rp {{ number_format($ringkasan['total'], 0, ',', '.') }}</strong> akan LUNAS.
                            </p>
                            <p>Tanggal {{ $tanggal }} · shift {{ $shift }} · akun {{ $this->namaAkunKlaim() }}</p>
                            <p>
                                Uang cair <strong>Rp {{ number_format((int) $cair, 0, ',', '.') }}</strong>{{ (int) $cair > 0 ? ' masuk ' . ($namaKas ?: $accIdKas) : ' (tidak ada baris Kas TU)' }}
                                · selisih <strong>{{ (int) $cair - $ringkasan['total'] < 0 ? 'rugi' : 'untung' }} Rp {{ number_format(abs((int) $cair - $ringkasan['total']), 0, ',', '.') }}</strong>
                            </p>
                            @if ($ringkasan['jumlahKecuali'] > 0)
                                <p>{{ number_format($ringkasan['jumlahKecuali'], 0, ',', '.') }} nota dikecualikan dan tetap menjadi piutang.</p>
                            @endif
                            <p class="px-3 py-2 text-xs border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-200 dark:bg-amber-900/20 dark:border-amber-700">
                                Salah proses bisa dibatalkan utuh lewat <strong>Riwayat Pelunasan Bulanan</strong>.
                            </p>
                        </div>
                        <div class="flex justify-end gap-2 px-5 py-4 border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <x-secondary-button type="button" wire:click="batalKonfirmasi"><x-ikon nama="batal" /> Batal</x-secondary-button>
                            <x-primary-button type="button" wire:click="prosesLunas" x-ref="btnYaLunas"
                                wire:loading.attr="disabled" wire:target="prosesLunas">
                                <span wire:loading.remove wire:target="prosesLunas" class="inline-flex items-center gap-2"><x-ikon nama="proses" /> Ya, lunaskan</span>
                                <span wire:loading wire:target="prosesLunas"><x-loading /> Memproses...</span>
                            </x-primary-button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </x-modal>

    {{-- ============ RIWAYAT PELUNASAN BULANAN (pembalik) ============ --}}
    <x-modal name="riwayat-pelunasan-klaim" size="4xl" focusable>
        <div class="flex flex-col">
            <x-modul-dokumen.header judul="Riwayat Pelunasan Bulanan" tutup="tutupRiwayatBatch"
                ikon="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z">
                Satu baris = satu proses pelunasan (semua nota bertanggal sama sampai detik). Batalkan bila salah proses.
                <x-slot:badge>
                    <x-badge variant="info">{{ $this->labelTab() }} · {{ now()->year }}</x-badge>
                    <x-badge variant="gray">{{ count($daftarBatch) }} proses</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="px-4 py-4 space-y-3 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="overflow-hidden border border-hairline rounded-2xl bg-canvas dark:bg-gray-900 dark:border-gray-700">
                    <div class="overflow-x-auto overflow-y-auto max-h-[60vh]">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 z-10 text-left text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                                <tr>
                                    <th class="px-4 py-2 font-semibold">Tanggal Proses</th>
                                    <th class="px-4 py-2 font-semibold text-right">Nota</th>
                                    <th class="px-4 py-2 font-semibold text-right">Tagihan</th>
                                    <th class="px-4 py-2 font-semibold text-right">Cair</th>
                                    <th class="px-4 py-2 font-semibold text-right">Selisih</th>
                                    <th class="w-16 px-4 py-2 font-semibold text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                @forelse ($daftarBatch as $batch)
                                    <tr wire:key="batch-klaim-{{ $loop->index }}-{{ str_replace([' ', '/', ':'], '', $batch['tgl']) }}">
                                        <td class="px-4 py-2 whitespace-nowrap">
                                            <div class="text-ink dark:text-gray-200">{{ $batch['tgl'] }}</div>
                                            <div class="text-xs text-muted dark:text-gray-400">
                                                Shift {{ $batch['shift'] ?: '-' }} · {{ implode(' · ', $batch['jalur']) }} · {{ $batch['petugas'] ?: '-' }}
                                            </div>
                                        </td>
                                        <td class="px-4 py-2 font-mono text-right text-ink dark:text-gray-200">{{ number_format($batch['jumlah'], 0, ',', '.') }}</td>
                                        <td class="px-4 py-2 font-mono text-right text-ink dark:text-gray-200 whitespace-nowrap">{{ number_format($batch['total'], 0, ',', '.') }}</td>
                                        <td class="px-4 py-2 font-mono text-right text-ink dark:text-gray-200 whitespace-nowrap">{{ number_format($batch['cair'], 0, ',', '.') }}</td>
                                        @php $selisihBatch = $batch['cair'] - $batch['total']; @endphp
                                        <td class="px-4 py-2 font-mono text-right whitespace-nowrap {{ $selisihBatch < 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-400' }}">{{ number_format($selisihBatch, 0, ',', '.') }}</td>
                                        <td class="px-4 py-2 text-center">
                                            @if ($batch['boleh'])
                                                <x-hapus-button action="batalBatch('{{ $batch['tgl'] }}')"
                                                    title="Batalkan pelunasan ini (salah proses)"
                                                    :message="'Batalkan pelunasan ' . $batch['tgl'] . '? ' . number_format($batch['jumlah'], 0, ',', '.') . ' nota (Rp ' . number_format($batch['total'], 0, ',', '.') . ') kembali menjadi piutang' . ($batch['cair'] > 0 ? ' dan pencairan Rp ' . number_format($batch['cair'], 0, ',', '.') . ' di Penerimaan Kas TU ikut dihapus.' : '.')"
                                                    confirmText="Ya, batalkan pelunasan" />
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-4 py-6 text-center text-muted-soft dark:text-gray-500">Belum ada pelunasan klaim tahun ini pada tab ini.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                <p class="text-xs text-muted dark:text-gray-400">
                    Pembatalan butuh hak hapus pembayaran piutang (Role Control) dan hanya untuk tahun berjalan. Ditolak bila ada nota
                    yang sudah menerima pembayaran lain sesudah proses tersebut. Satu nota yang salah cukup dihapus lewat tombol Riwayat di nota.
                </p>
            </div>

            <div class="flex justify-end px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <x-secondary-button type="button" wire:click="tutupRiwayatBatch"><x-ikon nama="batal" /> Tutup</x-secondary-button>
            </div>
        </div>
    </x-modal>
</div>

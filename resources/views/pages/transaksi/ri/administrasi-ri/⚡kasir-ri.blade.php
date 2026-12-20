<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Support\PesanOkPending;
use App\Support\PesanLabPending;
use App\Support\Kamar\PemicuSinkronKamar;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['kasir-ri'];

    public bool $isFormLocked = false;
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $riHdrNo = null;
    /** Penanda kunjungan sudah dimuat. Dokumennya sendiri tak pernah dibaca di sini. */
    public bool $dokumenTermuat = false;

    // ── Ringkasan Biaya ──
    public int $totalAll       = 0;
    public int $angsuranAwal   = 0;
    public int $riDiskon       = 0;
    public int $totalSetelahDiskon = 0;
    /** Uang yang masih ditagih ke pasien saat pulang = total − angsuran awal (≥ 0). */
    public int $sisaTagihan    = 0;
    /** Angsuran awal melebihi total tagihan → kelebihan dikembalikan ke pasien. */
    public int $kelebihanTitipan = 0;
    public int $kembalian      = 0;
    /** Rincian angsuran awal (titipan) untuk kartu di samping ringkasan — baris kecil, per kunjungan. */
    public array $daftarAngsuranAwal = [];

    // ── Detail Sum (untuk display) ──
    public int $sumRiVisit      = 0;
    public int $sumRiKonsul     = 0;
    public int $sumRiJasaMedis  = 0;
    public int $sumRiJasaDokter = 0;
    public int $sumRiLab        = 0;
    public int $sumRiRad        = 0;
    public int $sumRiTrfUgdRj   = 0;
    public int $sumRiLainLain   = 0;
    public int $sumRiOk         = 0;
    public int $sumRiRoom       = 0;
    public int $sumRiCService   = 0;
    public int $sumRiPerawatan  = 0;
    public int $sumRiBonResep   = 0;
    public int $sumRiObatPinjam = 0;
    public int $sumRiRtnObat    = 0;
    public int $sumAdminAge     = 0;
    public int $sumAdminStatus  = 0;

    // ── Form Pulang ──
    public ?string $exitDate = null;
    public ?string $outNo    = null;   // kode keterangan keluar
    public ?string $outDesc  = null;   // deskripsi keterangan keluar

    // ── Form Kasir ──
    public ?string $accId   = null;
    public ?string $accName = null;
    public ?int    $bayar   = null;

    // ── Status Transaksi ──
    public ?string $riStatus     = null;   // I / P
    public ?string $statusPulang = null;   // L / H

    // ── Step control ──
    // Urutan kerja kasir pulang: 1) tanggal pulang & hitung kamar → 2) periksa hari kamar yang
    // diakui → 3) tagihan akhir (diskon) → 4) pembayaran. Langkah 4 baru aktif setelah 1 & 2.
    public bool $tglPulangSudahDiproses = false;
    public bool $hariKamarDikonfirmasi = false;

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);

        if ($this->riHdrNo) {
            $this->loadKasirRI($this->riHdrNo);
        }
    }

    /* ===============================
     | LISTENER
     =============================== */
    /**
     * Biaya diubah di tab lain (Hari/tarif di tab Kamar, tindakan, obat, …) — dulu Kasir Pulang
     * tidak mendengarnya, jadi totalnya basi sampai modal dibuka ulang. Hanya hitung ulang;
     * isian kasir (bayar, akun kas, keterangan keluar) tidak di-reset.
     */
    #[On('administrasi-ri.updated')]
    public function onAdministrasiRiUpdated(): void
    {
        if ($this->riHdrNo && !$this->isFormLocked) {
            $this->hitungTotal();
        }
    }

    /* ===============================
     | LOV KETERANGAN KELUAR
     =============================== */
    #[On('lov.selected.outs-kasir-ri')]
    public function onOutsSelected(string $target, ?array $payload): void
    {
        $this->outNo   = $payload['out_no']   ?? null;
        $this->outDesc = $payload['out_desc'] ?? null;
        $this->resetErrorBag('outNo');
        $this->dispatch('focus-lov-kas-kasir-ri');
    }

    /* ===============================
     | LOV KAS
     =============================== */
    #[On('lov.selected.kas-kasir-ri')]
    public function onKasSelected(string $target, ?array $payload): void
    {
        $this->accId   = $payload['acc_id']   ?? null;
        $this->accName = $payload['acc_name'] ?? null;
        $this->resetErrorBag('accId');
        $this->dispatch('focus-input-bayar-ri');
    }

    /* ===============================
     | LOAD KASIR RI
     =============================== */
    public function loadKasirRI(int $riHdrNo): void
    {
        $this->resetKasir();
        $this->riHdrNo = $riHdrNo;
        $this->resetValidation();

        $this->dokumenTermuat = filled($this->findDataRI($riHdrNo) ?? []);

        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $hdr = DB::table('rstxn_rihdrs')
            ->select('ri_status', 'status_pulang', 'ri_diskon', 'acc_id', 'exit_date', 'out_no')
            ->where('rihdr_no', $riHdrNo)
            ->first();

        if (!$hdr) {
            $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
            return;
        }

        $this->riStatus     = $hdr->ri_status;
        $this->statusPulang = $hdr->status_pulang;
        $this->riDiskon     = (int) ($hdr->ri_diskon ?? 0);
        $this->outNo = $hdr->out_no;
        if ($hdr->out_no) {
            $this->outDesc = DB::table('rsmst_outs')->where('out_no', $hdr->out_no)->value('out_desc');
        }

        if ($hdr->exit_date) {
            $this->exitDate = Carbon::parse($hdr->exit_date)->format('d/m/Y H:i:s');
        } else {
            $this->exitDate = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        }

        if ($hdr->acc_id) {
            $this->accId   = $hdr->acc_id;
            $this->accName = DB::table('acmst_accounts')
                ->where('acc_id', $hdr->acc_id)
                ->value('acc_name') ?? $hdr->acc_id;
        }

        // Cek apakah trfrooms sudah punya end_date (tgl pulang sudah diproses)
        $maxTrfr = $this->getMaxTrfrNo($riHdrNo);
        if ($maxTrfr) {
            $endDate = DB::table('rsmst_trfrooms')
                ->where('trfr_no', $maxTrfr)
                ->value('end_date');
            $this->tglPulangSudahDiproses = !is_null($endDate);
        }

        if ($this->checkRIStatus($riHdrNo)) {
            $this->isFormLocked = true;
        }

        $this->hitungTotal();
        $this->incrementVersion('kasir-ri');
    }

    /* ===============================
     | LANGKAH 2 — PERIKSA HARI KAMAR (koreksi di tab Kamar, di sini hanya konfirmasi)
     =============================== */
    public function konfirmasiHariKamar(): void
    {
        if (!$this->tglPulangSudahDiproses) {
            $this->dispatch('toast', type: 'error', message: 'Proses tanggal pulang (langkah 1) dulu.');
            return;
        }
        $this->hariKamarDikonfirmasi = true;
        // LOV Keterangan Keluar membaca :disabled saat mount — versi naik = LOV dipasang ulang aktif.
        $this->incrementVersion('kasir-ri');
        $this->dispatch('focus-lov-outs-kasir-ri');
    }

    private function resetKasir(): void
    {
        $this->reset(['riHdrNo', 'dokumenTermuat', 'bayar', 'accId', 'accName', 'riStatus', 'statusPulang', 'exitDate', 'outNo', 'outDesc']);
        $this->resetVersion();
        $this->isFormLocked             = false;
        $this->tglPulangSudahDiproses   = false;
        $this->hariKamarDikonfirmasi    = false;
        $this->totalAll                 = 0;
        $this->angsuranAwal             = 0;
        $this->riDiskon                 = 0;
        $this->totalSetelahDiskon       = 0;
        $this->sisaTagihan              = 0;
        $this->kelebihanTitipan         = 0;
        $this->kembalian                = 0;
        $this->daftarAngsuranAwal       = [];
    }

    /* ===============================
     | HITUNG TOTAL
     =============================== */
    public function hitungTotal(): void
    {
        if (!$this->riHdrNo) {
            return;
        }

        $n = $this->riHdrNo;

        $hdr = DB::table('rstxn_rihdrs')
            ->select('admin_age', 'admin_status')
            ->where('rihdr_no', $n)
            ->first();

        $this->sumAdminAge    = (int) ($hdr->admin_age    ?? 0);
        $this->sumAdminStatus = (int) ($hdr->admin_status ?? 0);

        $this->sumRiVisit = (int) DB::table('rstxn_rivisits')
            ->where('rihdr_no', $n)->sum('visit_price');

        $this->sumRiKonsul = (int) DB::table('rstxn_rikonsuls')
            ->where('rihdr_no', $n)->sum('konsul_price');

        $this->sumRiJasaMedis = (int) DB::table('rstxn_riactparams')
            ->where('rihdr_no', $n)->selectRaw('nvl(sum(actp_price * actp_qty),0) as total')->value('total');

        $this->sumRiJasaDokter = (int) DB::table('rstxn_riactdocs')
            ->where('rihdr_no', $n)->selectRaw('nvl(sum(actd_price * actd_qty),0) as total')->value('total');

        $this->sumRiLab = (int) DB::table('rstxn_rilabs')
            ->where('rihdr_no', $n)->sum('lab_price');

        $this->sumRiRad = (int) DB::table('rstxn_riradiologs')
            ->where('rihdr_no', $n)->sum('rirad_price');

        // Transfer dari UGD/RJ — ambil semua kolom
        $this->sumRiTrfUgdRj = (int) DB::table('rstxn_ritempadmins')
            ->where('rihdr_no', $n)
            ->selectRaw('nvl(sum(
                nvl(rj_admin,0) + nvl(poli_price,0) + nvl(acte_price,0) +
                nvl(actp_price,0) + nvl(actd_price,0) + nvl(obat,0) +
                nvl(rad,0) + nvl(lab,0) + nvl(other,0) + nvl(rs_admin,0) + nvl(ok,0)
            ),0) as total')
            ->value('total');

        $this->sumRiLainLain = (int) DB::table('rstxn_riothers')
            ->where('rihdr_no', $n)->sum('other_price');

        $this->sumRiOk = (int) DB::table('rstxn_rioks')
            ->where('rihdr_no', $n)->sum('ok_price');

        $room = DB::table('rsmst_trfrooms')
            ->where('rihdr_no', $n)
            ->selectRaw("nvl(sum(room_price      * ROUND(nvl(day, nvl(end_date,sysdate+1)-nvl(start_date,sysdate)))),0) as room_total")
            ->selectRaw("nvl(sum(common_service  * ROUND(nvl(day, nvl(end_date,sysdate+1)-nvl(start_date,sysdate)))),0) as cs_total")
            ->selectRaw("nvl(sum(perawatan_price * ROUND(nvl(day, nvl(end_date,sysdate+1)-nvl(start_date,sysdate)))),0) as perwt_total")
            ->first();

        $this->sumRiRoom      = (int) ($room->room_total  ?? 0);
        $this->sumRiCService  = (int) ($room->cs_total    ?? 0);
        $this->sumRiPerawatan = (int) ($room->perwt_total ?? 0);

        $this->sumRiBonResep = (int) DB::table('rstxn_ribonobats')
            ->where('rihdr_no', $n)->sum('ribon_price');

        $this->sumRiRtnObat = (int) DB::table('rstxn_riobatrtns')
            ->where('rihdr_no', $n)
            ->selectRaw('nvl(sum(riobat_qty * riobat_price),0) as total')->value('total');

        $this->sumRiObatPinjam = (int) DB::table('rstxn_riobats')
            ->where('rihdr_no', $n)
            ->selectRaw('nvl(sum(riobat_qty * riobat_price),0) as total')->value('total');

        $this->totalAll =
            $this->sumRiOk +
            $this->sumRiLainLain +
            $this->sumRiRad +
            $this->sumRiVisit +
            $this->sumRiKonsul +
            $this->sumRiObatPinjam +
            $this->sumRiJasaMedis +
            $this->sumRiJasaDokter +
            $this->sumRiLab +
            $this->sumRiRoom +
            $this->sumRiPerawatan +
            $this->sumRiCService +
            $this->sumAdminAge +
            $this->sumRiBonResep +
            $this->sumAdminStatus +
            $this->sumRiTrfUgdRj -
            $this->sumRiRtnObat;

        // Angsuran awal (titipan) yang sudah dibayar selama perawatan — rincian + total
        $this->daftarAngsuranAwal = DB::table('rstxn_ripaymentdtls as p')
            ->leftJoin('acmst_accounts as a', 'a.acc_id', '=', 'p.acc_id')
            ->leftJoin('immst_employers as e', 'e.emp_id', '=', 'p.emp_id')
            ->where('p.rihdr_no', $n)
            ->orderBy('p.ripay_date')
            ->orderBy('p.ripay_no')
            ->get([
                'p.ripay_no',
                DB::raw("to_char(p.ripay_date, 'dd/mm/yyyy hh24:mi') as ripay_date"),
                'p.ripay_bayar',
                'p.shift',
                'p.acc_id',
                'a.acc_name',
                'p.emp_id',
                'e.emp_name',
            ])
            ->map(fn($row) => (array) $row)
            ->toArray();
        $this->angsuranAwal = (int) collect($this->daftarAngsuranAwal)->sum('ripay_bayar');

        $this->recalcSisa();
    }

    private function recalcSisa(): void
    {
        $this->totalSetelahDiskon = max(0, $this->totalAll - $this->riDiskon);
        $this->sisaTagihan        = max(0, $this->totalSetelahDiskon - $this->angsuranAwal);
        $this->kelebihanTitipan   = max(0, $this->angsuranAwal - $this->totalSetelahDiskon);
        $this->hitungKembalian();
    }

    /* ===============================
     | REAKTIF
     =============================== */
    public function updatedRiDiskon(): void
    {
        $this->riDiskon = max(0, (int) $this->riDiskon);
        $this->recalcSisa();
    }

    public function updatedBayar(): void
    {
        $this->hitungKembalian();
    }

    private function hitungKembalian(): void
    {
        $bayar = (int) ($this->bayar ?? 0);
        // Nominal Bayar = TOTAL tagihan (termasuk titipan), bukan sisanya — lihat postTransaksi().
        $this->kembalian = max(0, $bayar - $this->totalSetelahDiskon);
    }

    /** Isi Nominal Bayar dengan total tagihan (kasus lunas — paling sering). */
    public function isiBayarTotal(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->bayar = $this->totalSetelahDiskon;
        $this->resetErrorBag('bayar');
        $this->hitungKembalian();
        $this->incrementVersion('kasir-ri');
        $this->dispatch('focus-input-bayar-ri');
    }

    /* ===============================
     | REFRESH TGL KE SEKARANG
     =============================== */
    public function refreshExitDate(): void
    {
        if ($this->tglPulangSudahDiproses || $this->isFormLocked) {
            return;
        }
        $this->exitDate = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->resetErrorBag('exitDate');
    }

    /* ===============================
     | HELPER — max trfr_no
     =============================== */
    private function getMaxTrfrNo(int $riHdrNo): ?int
    {
        return DB::table('rsmst_trfrooms')
            ->where('rihdr_no', $riHdrNo)
            ->max('trfr_no');
    }

    /* ===============================
     | STEP 1 — UPDATE TGL PULANG
     =============================== */
    public function updateTglPulang(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $this->validateOnly('exitDate', [
            'exitDate' => ['required', 'date_format:d/m/Y H:i:s'],
        ], [
            'exitDate.required'     => ':attribute wajib diisi.',
            'exitDate.date_format'  => 'Format tanggal: dd/mm/yyyy hh:mm:ss.',
        ]);

        $maxTrfrNo = $this->getMaxTrfrNo($this->riHdrNo);

        if (!$maxTrfrNo) {
            $this->dispatch('toast', type: 'error', message: 'Data kamar tidak ditemukan. Pastikan kamar sudah ditambahkan.');
            return;
        }

        try {
            DB::transaction(function () use ($maxTrfrNo) {
                $this->lockRIRow($this->riHdrNo);

                // Hitung jumlah hari: ceil((exit_date - start_date), min 1)
                $longDay = DB::table('rsmst_trfrooms')
                    ->where('trfr_no', $maxTrfrNo)
                    ->selectRaw(
                        "CEIL(DECODE(
                            TO_DATE(?, 'dd/mm/yyyy hh24:mi:ss') - start_date,
                            0, 1,
                            TO_DATE(?, 'dd/mm/yyyy hh24:mi:ss') - start_date
                        )) as longday",
                        [$this->exitDate, $this->exitDate]
                    )
                    ->value('longday');

                // Hari 0 yang disetel manual (kamar transit, tak ditagih) dipertahankan
                $hariLama = DB::table('rsmst_trfrooms')->where('trfr_no', $maxTrfrNo)->value('day');
                $hariPulang = ($hariLama !== null && (int) $hariLama === 0) ? 0 : max(1, (int) $longDay);

                DB::table('rsmst_trfrooms')
                    ->where('trfr_no', $maxTrfrNo)
                    ->update([
                        'end_date' => DB::raw("TO_DATE('" . $this->exitDate . "','dd/mm/yyyy hh24:mi:ss')"),
                        'day'      => $hariPulang,
                    ]);

                $this->appendAdminLogRI($this->riHdrNo, "Proses Tgl Pulang — kamar #{$maxTrfrNo} ditutup (Selesai: {$this->exitDate}, Hari: {$hariPulang})");
            });

            $this->tglPulangSudahDiproses = true;
            $this->hariKamarDikonfirmasi = false;
            $this->hitungTotal();
            $this->incrementVersion('kasir-ri');
            // end_date & day kamar terakhir berubah → tab Kamar (Selesai/Hari) & Total Tagihan header
            // Administrasi ikut dimuat ulang. Dulu terlewat: keduanya basi sampai modal dibuka ulang.
            $this->dispatch('administrasi-ri.updated');
            $this->dispatch('toast', type: 'success', message: 'Tanggal pulang & perhitungan kamar berhasil diproses.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal proses tanggal pulang: ' . $e->getMessage());
        }
    }

    /* ===============================
     | PEMBALIK LANGKAH 1 — buka lagi kamar terakhir
     |
     | Dipakai bila sesudah Proses Tgl Pulang ternyata ada tambahan/pindah kamar atau tanggal
     | pulang salah. Sama dengan cara batalTransaksi() membuka kamar: end_date & day dikosongkan,
     | hari kembali berjalan otomatis. Hanya selama pasien masih dirawat (belum Proses Pulang).
     =============================== */
    public function batalTglPulang(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        if (!$this->tglPulangSudahDiproses) {
            return;
        }

        $maxTrfrNo = $this->getMaxTrfrNo($this->riHdrNo);
        if (!$maxTrfrNo) {
            $this->dispatch('toast', type: 'error', message: 'Data kamar tidak ditemukan.');
            return;
        }

        try {
            DB::transaction(function () use ($maxTrfrNo) {
                $this->lockRIRow($this->riHdrNo);

                if ($this->checkRIStatus($this->riHdrNo)) {
                    throw new \RuntimeException('Pasien sudah diproses pulang oleh user lain.');
                }

                $kamar = DB::table('rsmst_trfrooms')
                    ->where('trfr_no', $maxTrfrNo)
                    ->select(DB::raw("to_char(end_date, 'dd/mm/yyyy hh24:mi:ss') as selesai"), 'day')
                    ->first();

                DB::table('rsmst_trfrooms')
                    ->where('trfr_no', $maxTrfrNo)
                    ->update(['end_date' => null, 'day' => null]);

                $this->appendAdminLogRI($this->riHdrNo, "Batal Proses Tgl Pulang — kamar #{$maxTrfrNo} dibuka lagi (Selesai: "
                    . ($kamar->selesai ?? '-') . ', Hari: ' . ($kamar->day ?? '-') . ' → kosong / berjalan)');
            });

            $this->tglPulangSudahDiproses = false;
            $this->hariKamarDikonfirmasi = false;
            $this->exitDate = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
            $this->hitungTotal();
            $this->incrementVersion('kasir-ri');
            $this->dispatch('administrasi-ri.updated');
            $this->dispatch('toast', type: 'success', message: 'Kamar terakhir dibuka lagi. Proses Tgl Pulang bisa diulang.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kamar: ' . $e->getMessage());
        }
    }

    /* ===============================
     | VALIDASI
     =============================== */
    protected function rules(): array
    {
        return [
            'exitDate' => ['required', 'date_format:d/m/Y H:i:s'],
            'outNo'    => ['required', 'string'],
            'accId'    => ['required', 'string'],
            'bayar' => ['required', 'integer', 'min:0'],
            'riDiskon' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function messages(): array
    {
        return [
            'exitDate.required'    => ':attribute wajib diisi.',
            'exitDate.date_format' => 'Format tanggal: dd/mm/yyyy hh:mm:ss.',
            'outNo.required'       => ':attribute belum diisi.',
            'accId.required'       => ':attribute belum dipilih.',
            'bayar.required'       => 'Kolom Bayar masih kosong.',
            'bayar.min'            => ':attribute tidak valid.',
            'bayar.integer' => ':attribute harus angka bulat.',
            'riDiskon.integer' => ':attribute harus angka bulat.',
            'riDiskon.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'bayar' => 'Nominal bayar',
            'riDiskon' => 'Diskon',
            'exitDate' => 'Tanggal pulang',
            'outNo' => 'Keterangan keluar',
            'accId' => 'Akun kas',
        ];
    }

    /* ===============================
     | STEP 2 — POST TRANSAKSI
     =============================== */
    public function postTransaksi(): void
    {
        if (!auth()->user()->can('kasir.ri.posting')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk memposting transaksi.');
            return;
        }

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        // Cek akun kas user
        $cekAkunKas = DB::table('user_kas')
            ->where('user_id', auth()->id())
            ->count();

        if ($cekAkunKas === 0) {
            $this->dispatch('toast', type: 'error', message: 'Akun kas anda belum terkonfigurasi. Hubungi administrator.');
            return;
        }

        if (!DB::table('rstxn_rihdrs')->where('rihdr_no', $this->riHdrNo)->exists()) {
            $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
            return;
        }

        if ($this->checkRIStatus($this->riHdrNo)) {
            $this->dispatch('toast', type: 'info', message: 'Data sudah diproses sebelumnya.');
            return;
        }

        // Guard MAJU: lab RI harus selesai sebelum proses pulang (konsisten dgn RJ/UGD).
        // Operasi MUNDUR (batal) tetap TIDAK diblok lab pending.
        if ($this->checkLabPendingRI($this->riHdrNo)) {
            $this->dispatch('toast', type: 'error', message: PesanLabPending::rangkai('RI', $this->riHdrNo, 'Proses pulang tidak bisa dilakukan.'), opts: PesanLabPending::OPSI_TOAST);
            return;
        }

        // Guard MAJU: pasien yang sudah dikirim ke Kamar Operasi belum boleh pulang
        // sebelum biayanya dikembalikan (Trf Biaya-INAP). Transfer mensyaratkan
        // ri_status='I', jadi kalau pasien terlanjur pulang biayanya tidak akan
        // pernah bisa masuk tagihan.
        if ($this->checkOkPendingRI($this->riHdrNo)) {
            $pesan = PesanOkPending::rangkai($this->daftarOkPendingRI($this->riHdrNo), 'RI', $this->riHdrNo, 'Proses pulang tidak bisa dilakukan.');
            $this->dispatch('toast', type: 'error', message: $pesan, opts: PesanOkPending::OPSI_TOAST);
            return;
        }

        // Cek perhitungan kamar sudah diproses
        if (!$this->tglPulangSudahDiproses) {
            $this->dispatch('toast', type: 'error', message: 'Data perhitungan kamar belum diproses. Klik "Proses Tgl Pulang" terlebih dahulu.');
            return;
        }

        if (!$this->hariKamarDikonfirmasi) {
            $this->dispatch('toast', type: 'error', message: 'Periksa hari kamar (langkah 2) lalu klik "Hari kamar sudah benar" terlebih dahulu.');
            return;
        }

        $this->validate();

        $empId = auth()->user()->emp_id ?? null;

        if (!$empId) {
            $this->dispatch('toast', type: 'error', message: 'EMP ID belum diisi di profil user. Hubungi administrator.');
            return;
        }

        /*
         * ATURAN ANGSURAN AWAL (keputusan user 2026-11-17, sejalan jurnal 6i):
         * saat pulang seluruh titipan dianggap DIKEMBALIKAN ke pasien (jurnal "PENGEMBALIAN
         * ANGSURAN AWAL"), lalu pelunasan dicatat sebesar Nominal Bayar. Maka kasir mengetik
         * TOTAL tagihan, bukan sisa. Uang fisik = Nominal − titipan (negatif = kembalikan kelebihan).
         * Nominal di bawah titipan (dan di bawah total) = kas tercatat kurang dari uang yang
         * benar-benar sudah diterima → ditolak.
         */
        $angsuranAwalKini = (int) DB::table('rstxn_ripaymentdtls')->where('rihdr_no', $this->riHdrNo)->sum('ripay_bayar');
        $batasBawah       = min($angsuranAwalKini, $this->totalSetelahDiskon);
        if ((int) $this->bayar < $batasBawah) {
            $this->addError('bayar', 'Nominal Bayar adalah TOTAL tagihan termasuk titipan — minimal Rp ' . number_format($batasBawah) . ' (angsuran awal yang sudah diterima).');
            $this->dispatch('toast', type: 'error', message: 'Nominal Bayar kurang dari angsuran awal yang sudah diterima.');
            return;
        }

        $bayar              = (int) $this->bayar;
        $totalSetelahDiskon = $this->totalSetelahDiskon;
        $newStatusPulang    = null;

        try {
            DB::transaction(function () use ($bayar, $totalSetelahDiskon, $empId, &$newStatusPulang) {
                $this->lockRIRow($this->riHdrNo);

                if ($this->checkRIStatus($this->riHdrNo)) {
                    throw new \RuntimeException('Data sudah diproses oleh user lain.');
                }

                $hdr = DB::table('rstxn_rihdrs')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->first();

                // Buka lock pasien
                DB::table('rsmst_pasiens')
                    ->where('reg_no', $hdr->reg_no)
                    ->update(['lockstatus' => null]);

                $exitDateRaw = DB::raw("TO_DATE('" . $this->exitDate . "','dd/mm/yyyy hh24:mi:ss')");

                // Shift saat transaksi pembayaran (RI inap berhari-hari, beda dari shift masuk).
                // Pakai tabel rstxn_shiftctls (pola sama dgn penerimaan/pengeluaran kas TU).
                $shiftNow = (string) (DB::table('rstxn_shiftctls')
                    ->whereNotNull('shift_start')
                    ->whereNotNull('shift_end')
                    ->whereRaw("to_char(sysdate,'HH24:MI:SS') between shift_start and shift_end")
                    ->value('shift') ?? '1');

                if ($bayar >= $totalSetelahDiskon) {
                    // LUNAS
                    $newStatusPulang = 'L';

                    DB::table('rstxn_rihdrs')
                        ->where('rihdr_no', $this->riHdrNo)
                        ->update([
                            'emp_id'        => $empId,
                            'ri_diskon'     => $this->riDiskon,
                            'ri_bayar'      => $bayar,
                            'ri_titip'      => $totalSetelahDiskon,
                            'status_pulang' => 'L',
                            'payment_date'  => $exitDateRaw,
                            'out_no'        => $this->outNo,
                            'exit_date'     => $exitDateRaw,
                            'ri_status'     => 'P',
                            'acc_id'        => $this->accId,
                        ]);

                    DB::table('rstxn_ripaymentpdtls')->insert([
                        'ripay_no'    => DB::raw('ripayp_seq.nextval'),
                        'ripay_date'  => $exitDateRaw,
                        'ripay_bayar' => $totalSetelahDiskon,
                        'rihdr_no'    => $this->riHdrNo,
                        'emp_id'      => $empId,
                        'acc_id'      => $this->accId,
                        'shift'       => $shiftNow,
                    ]);
                } else {
                    // BON / HUTANG
                    $newStatusPulang = 'H';

                    DB::table('rstxn_rihdrs')
                        ->where('rihdr_no', $this->riHdrNo)
                        ->update([
                            'emp_id'        => $empId,
                            'ri_diskon'     => $this->riDiskon,
                            'ri_bayar'      => $bayar,
                            'ri_titip'      => $bayar,
                            'status_pulang' => 'H',
                            'out_no'        => $this->outNo,
                            'exit_date'     => $exitDateRaw,
                            'ri_status'     => 'P',
                            'acc_id'        => $this->accId,
                        ]);

                    DB::table('rstxn_ripaymentpdtls')->insert([
                        'ripay_no'    => DB::raw('ripayp_seq.nextval'),
                        'ripay_date'  => $exitDateRaw,
                        'ripay_bayar' => $bayar,
                        'rihdr_no'    => $this->riHdrNo,
                        'emp_id'      => $empId,
                        'acc_id'      => $this->accId,
                        'shift'       => $shiftNow,
                    ]);
                }

                $this->appendAdminLogRI($this->riHdrNo, 'Proses Pulang — ' . ($newStatusPulang === 'L' ? 'Lunas' : 'Bon/Hutang')
                    . ', bayar Rp ' . number_format($bayar, 0, ',', '.') . ' dari total Rp ' . number_format((int) $totalSetelahDiskon, 0, ',', '.')
                    . ' (diskon Rp ' . number_format((int) $this->riDiskon, 0, ',', '.') . ', akun ' . ($this->accId ?: '-')
                    . ", shift {$shiftNow}, tgl pulang {$this->exitDate})");
            });

            // Bed kosong → Aplicares/SIRS; riwayat kamar Encounter disapu sekalian. Antrean berjeda, tanpa toast.
            PemicuSinkronKamar::jadwalkanKamarKunjungan((string) $this->riHdrNo, true);

            $this->statusPulang = $newStatusPulang;
            $this->riStatus     = 'P';
            $this->isFormLocked = true;
            $this->bayar        = null;
            $this->kembalian    = 0;
            $this->hitungTotal();
            $this->incrementVersion('kasir-ri');

            $msg = $newStatusPulang === 'L'
                ? 'Pembayaran lunas berhasil. Pasien dinyatakan pulang.'
                : 'Pembayaran bon/hutang berhasil. Pasien dinyatakan pulang.';

            $this->dispatch('toast', type: 'success', message: $msg);
            $this->dispatch('administrasi-ri.updated');

            // SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): rawat inap selesai (exitDate tercatat) → kondisi pulang,
            // prognosis, perencanaan pulang, RTL + sapuan isian berjalan yang belum terkirim. Finish Encounter/Episode
            // & Resume Medis TIDAK di sini (manual, sama dengan RJ/UGD).
            if (!AntreanSatuSehat::jadwalkanPemicuRi((string) $this->riHdrNo, 'pasien-pulang')) {
                $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memproses pembayaran: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BATAL TRANSAKSI
     =============================== */
    public function batalTransaksi(): void
    {
        if (!auth()->user()->can('kasir.ri.batal')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk membatalkan transaksi pulang.');
            return;
        }

        if (!$this->riHdrNo) {
            $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                // Guard MUNDUR: return obat yang sudah dikirim ke Apotek harus dibatalkan dulu,
                // supaya return tidak bisa diubah sementara stoknya sudah pindah.
                $daftarTrfNo = $this->daftarTransferReturnObatRI($this->riHdrNo);
                if ($daftarTrfNo !== []) {
                    throw new \RuntimeException('Return obat sudah dikirim ke Apotek (Transfer #' . implode(', #', $daftarTrfNo) . '). Tekan Batal Kirim di tab Return Obat dulu.');
                }

                $hdr = DB::table('rstxn_rihdrs')
                    ->select('reg_no', 'ri_status')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->first();

                // Hanya membatalkan PULANG (P → I). Tanpa guard ini, menekannya pada kunjungan Batal (F)
                // mengaktifkan inap lagi dan membuka kamarnya di luar Kembalikan Batal.
                $pesanStatus = match ($hdr->ri_status ?? 'I') {
                    'F' => 'Rawat inap ini sudah berstatus Batal.',
                    'I' => 'Pasien belum pulang, tidak ada transaksi pulang yang bisa dibatalkan.',
                    default => null,
                };
                if ($pesanStatus) {
                    throw new \RuntimeException($pesanStatus);
                }

                // Guard MUNDUR: bayaran lewat menu piutang = baris bertanggal SESUDAH tanggal pulang (bayar kasir
                // pulang bertanggal = exit_date; kriteria sama dengan menu piutang). Ikut terhapus kalau batal di sini.
                $jumlahBayarPiutang = DB::table('rstxn_ripaymentpdtls as p')
                    ->join('rstxn_rihdrs as h', 'h.rihdr_no', '=', 'p.rihdr_no')
                    ->where('p.rihdr_no', $this->riHdrNo)
                    ->whereColumn('p.ripay_date', '>', 'h.exit_date')
                    ->count();
                if ($jumlahBayarPiutang > 0) {
                    throw new \RuntimeException("Sudah ada {$jumlahBayarPiutang} pembayaran piutang sesudah pulang. Hapus dulu lewat Keuangan → Pembayaran Piutang Per Pasien (mulai yang terbaru), lalu ulangi Batal Transaksi.");
                }

                // Untuk log: apa yang dibatalkan (dibaca sebelum dihapus/di-reset).
                $sebelum = DB::table('rstxn_rihdrs')
                    ->select('status_pulang', 'ri_bayar', 'acc_id', DB::raw("to_char(exit_date,'dd/mm/yyyy hh24:mi:ss') as tgl_pulang"))
                    ->where('rihdr_no', $this->riHdrNo)
                    ->first();
                $bayarDihapus = (int) DB::table('rstxn_ripaymentpdtls')->where('rihdr_no', $this->riHdrNo)->sum('ripay_bayar');

                // Hapus payment final
                DB::table('rstxn_ripaymentpdtls')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->delete();

                // Reset header RI ke status Inap
                DB::table('rstxn_rihdrs')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->update([
                        'emp_id'        => null,
                        'ri_bayar'      => 0,
                        'ri_titip'      => 0,
                        'ri_diskon'     => 0,
                        'status_pulang' => null,
                        'payment_date'  => null,
                        'out_no'        => null,
                        'exit_date'     => null,
                        'ri_status'     => 'I',
                        'acc_id'        => null,
                    ]);

                // Buka end_date kamar terakhir
                $maxTrfrNo = $this->getMaxTrfrNo($this->riHdrNo);
                if ($maxTrfrNo) {
                    DB::table('rsmst_trfrooms')
                        ->where('trfr_no', $maxTrfrNo)
                        ->update(['end_date' => null, 'day' => null]);
                }

                // Kembalikan lock pasien
                if ($hdr && $hdr->reg_no) {
                    DB::table('rsmst_pasiens')
                        ->where('reg_no', $hdr->reg_no)
                        ->update(['lockstatus' => '1']);
                }

                $this->appendAdminLogRI($this->riHdrNo, 'Batal Transaksi Pulang — status '
                    . (($sebelum->status_pulang ?? '') === 'L' ? 'Lunas' : (($sebelum->status_pulang ?? '') === 'H' ? 'Bon/Hutang' : ($sebelum->status_pulang ?? '-')))
                    . ' → kembali Dirawat; pembayaran Rp ' . number_format($bayarDihapus, 0, ',', '.') . ' dihapus (akun ' . ($sebelum->acc_id ?? '-')
                    . ', tgl pulang ' . ($sebelum->tgl_pulang ?? '-') . ')');
            });

            $this->riStatus              = 'I';
            $this->statusPulang          = null;
            $this->isFormLocked          = false;
            $this->tglPulangSudahDiproses = false;
            $this->exitDate              = null;
            $this->outNo                 = null;
            $this->outDesc               = null;
            $this->accId                 = null;
            $this->accName               = null;
            $this->bayar                 = null;
            $this->riDiskon              = 0;
            $this->kembalian             = 0;

            $this->hitungTotal();
            $this->incrementVersion('kasir-ri');
            // Pasien kembali dirawat → bed terisi lagi (Aplicares/SIRS), antrean berjeda, tanpa toast.
            PemicuSinkronKamar::jadwalkanKamarKunjungan((string) $this->riHdrNo);
            $this->dispatch('toast', type: 'success', message: 'Transaksi berhasil dibatalkan. Status pasien kembali ke Rawat Inap.');
            $this->dispatch('administrasi-ri.updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membatalkan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BATAL INAP → status 'F' (Batal)
     | Soft-cancel admisi RI: record TETAP ada (laporan SIRS/manajemen sudah
     | mengecualikan 'F'), hanya boleh bila BELUM ada transaksi & BUKAN dari transfer.
     =============================== */
    public function batalInap(): void
    {
        if (!auth()->user()->can('kasir.ri.batalInap')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk membatalkan inap.');
            return;
        }

        if (!$this->riHdrNo) {
            $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $hdr = DB::table('rstxn_rihdrs')
                    ->select('reg_no', 'ri_status')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->first();

                if (!$hdr) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                $status = $hdr->ri_status ?? 'I';
                if ($status === 'F') {
                    throw new \RuntimeException('Inap ini sudah berstatus Batal.');
                }
                if ($status !== 'I') {
                    throw new \RuntimeException('Status bukan Dirawat. Batalkan transaksi pulang lebih dulu.');
                }

                // Tidak boleh untuk RI hasil transfer UGD/RJ — gunakan Batal Transfer di kasir asal.
                $dariTransfer = DB::table('rstxn_ritempadmins')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->whereIn('tempadm_flag', ['UGD', 'RJ'])
                    ->exists();
                if ($dariTransfer) {
                    throw new \RuntimeException('RI ini berasal dari transfer UGD/RJ. Gunakan "Batal Transfer" di kasir asal.');
                }

                // Guard integritas billing: belum ada transaksi apa pun.
                $adaTransaksi =
                    DB::table('rstxn_rivisits')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_rikonsuls')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_riactparams')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_riactdocs')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_rilabs')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_riradiologs')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_rioks')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_riobats')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_riothers')->where('rihdr_no', $this->riHdrNo)->exists()
                    || DB::table('rstxn_ripaymentdtls')->where('rihdr_no', $this->riHdrNo)->exists();

                if ($adaTransaksi) {
                    throw new \RuntimeException('RI sudah ada transaksi (visit/obat/lab/dll). Batal inap tidak bisa dilakukan.');
                }

                // Set status Batal (soft).
                DB::table('rstxn_rihdrs')
                    ->where('rihdr_no', $this->riHdrNo)
                    ->update(['ri_status' => 'F']);

                // Bebaskan bed: tutup end_date kamar terakhir.
                $maxTrfrNo = $this->getMaxTrfrNo($this->riHdrNo);
                if ($maxTrfrNo) {
                    DB::table('rsmst_trfrooms')
                        ->where('trfr_no', $maxTrfrNo)
                        ->update(['end_date' => DB::raw('SYSDATE')]);
                }

                // Unlock pasien (kembali tersedia).
                if ($hdr->reg_no) {
                    DB::table('rsmst_pasiens')
                        ->where('reg_no', $hdr->reg_no)
                        ->update(['lockstatus' => '1']);
                }

                $this->appendAdminLogRI($this->riHdrNo, 'Batal Inap (status F)');
            });

            // Bed kosong → Aplicares/SIRS lewat antrean berjeda, tanpa toast.
            PemicuSinkronKamar::jadwalkanKamarKunjungan((string) $this->riHdrNo);
            $this->riStatus     = 'F';
            $this->isFormLocked = true;
            $this->incrementVersion('kasir-ri');
            $this->dispatch('toast', type: 'success', message: 'Inap berhasil dibatalkan (status Batal).');
            $this->dispatch('administrasi-ri.updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal batal inap: ' . $e->getMessage());
        }
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('kasir-ri', [$riHdrNo ?? 'new']) }}">

    {{-- LOCKED BANNER --}}
    @if ($isFormLocked)
        <div class="flex items-center justify-between gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                </svg>
                @if ($riStatus === 'F')
                    Rawat inap sudah dibatalkan — transaksi terkunci.
                @else
                    Pasien sudah pulang ({{ $statusPulang === 'L' ? 'LUNAS' : 'BON/HUTANG' }}) — transaksi terkunci.
                @endif
            </div>
            {{-- Batal Transaksi Pulang — Admin, Supervisor Tu (Tu tidak boleh batal) --}}
            @if ($riStatus !== 'F')
            @can('kasir.ri.batal')
            <x-confirm-button variant="danger" :action="'batalTransaksi()'" title="Batal Transaksi Pulang"
                message="Yakin ingin membatalkan? Status pasien akan dikembalikan ke Rawat Inap dan data payment dihapus."
                confirmText="Ya, batalkan" cancelText="Batal">
                <x-ikon nama="batalkan" />
                Batal Transaksi
            </x-confirm-button>
            @endcan
            @endif
        </div>
    @endif

    @php $siapBayar = $tglPulangSudahDiproses && $hariKamarDikonfirmasi; @endphp

    @if (!$isFormLocked)

        {{-- LANGKAH 1 — TGL PULANG & PERHITUNGAN KAMAR --}}
        <div class="p-4 border rounded-2xl
            {{ $tglPulangSudahDiproses
                ? 'border-emerald-200 dark:border-emerald-800/40 bg-emerald-50/50 dark:bg-emerald-900/10'
                : 'border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40' }}">

            <div class="flex items-center gap-2 mb-3">
                <span class="inline-flex items-center justify-center w-6 h-6 text-xs font-bold text-white rounded-full
                    {{ $tglPulangSudahDiproses ? 'bg-emerald-500' : 'bg-gray-400' }}">
                    1
                </span>
                <h4 class="text-sm font-semibold {{ $tglPulangSudahDiproses ? 'text-success dark:text-success' : 'text-body dark:text-gray-300' }}">
                    Proses Tanggal Pulang & Perhitungan Kamar
                </h4>
                @if ($tglPulangSudahDiproses)
                    <x-badge variant="success" class="text-xs">Selesai</x-badge>
                    <div class="ml-auto">
                        <x-confirm-button variant="warning-soft" :action="'batalTglPulang()'" title="Ulangi Proses Tgl Pulang"
                            message="Buka lagi kamar terakhir? Tanggal keluar & hari kamar dikosongkan (hari kembali berjalan), lalu Proses Tgl Pulang bisa diulang — mis. ada tambahan/pindah kamar atau tanggal pulang salah."
                            confirmText="Ya, buka lagi" cancelText="Batal">
                            <x-ikon nama="kembalikan" />
                            Ulangi
                        </x-confirm-button>
                    </div>
                @endif
            </div>

            <div class="flex items-end gap-2">
                <div class="w-64">
                    <x-input-label value="Tanggal Pulang" class="mb-1" />
                    <x-text-input wire:model="exitDate" placeholder="dd/mm/yyyy hh:mm:ss"
                        class="w-full text-sm font-mono" :disabled="$tglPulangSudahDiproses" />
                    <x-input-error :messages="$errors->get('exitDate')" class="mt-1" />
                </div>

                @if (!$tglPulangSudahDiproses)
                    {{-- Set tanggal pulang ke waktu sekarang — komponen baku x-now-button --}}
                    <x-now-button wire:click="refreshExitDate" title="Set ke tanggal & jam sekarang" />

                    <x-primary-button wire:click="updateTglPulang" wire:loading.attr="disabled"
                        wire:target="updateTglPulang">
                        <span wire:loading.remove wire:target="updateTglPulang" class="inline-flex items-center gap-2"><x-ikon nama="proses" /> Proses Tgl Pulang</span>
                        <span wire:loading wire:target="updateTglPulang"><x-loading /></span>
                    </x-primary-button>
                @endif
            </div>
        </div>

        {{-- LANGKAH 2 — PERIKSA HARI KAMAR YANG DIAKUI --}}
        <div class="p-4 border rounded-2xl
            {{ $hariKamarDikonfirmasi
                ? 'border-emerald-200 dark:border-emerald-800/40 bg-emerald-50/50 dark:bg-emerald-900/10'
                : 'border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40' }}">

            <div class="flex flex-wrap items-center gap-2 mb-2">
                <span class="inline-flex items-center justify-center w-6 h-6 text-xs font-bold text-white rounded-full
                    {{ $hariKamarDikonfirmasi ? 'bg-emerald-500' : ($tglPulangSudahDiproses ? 'bg-brand-green dark:bg-brand-lime dark:text-gray-900' : 'bg-gray-300') }}">
                    2
                </span>
                <h4 class="text-sm font-semibold {{ $hariKamarDikonfirmasi ? 'text-success dark:text-success' : 'text-body dark:text-gray-300' }}">
                    Periksa Hari Kamar yang Diakui
                </h4>
                @if ($hariKamarDikonfirmasi)
                    <x-badge variant="success" class="text-xs">Sudah dicek</x-badge>
                @elseif (!$tglPulangSudahDiproses)
                    <span class="text-xs text-muted-soft italic">— Selesaikan langkah 1 terlebih dahulu</span>
                @endif
            </div>
            <p class="mb-3 text-xs text-muted dark:text-gray-400">
                Hari kamar dihitung otomatis saat langkah 1. Periksa di tab <strong>Kamar</strong> — bila jumlah
                hari yang ditagih berbeda (mis. menginap kurang dari 24 jam diakui 1 hari, atau 0 untuk kamar
                transit), ubah kolom Hari di sana. Total di bawah ikut diperbarui otomatis.
            </p>

            @if ($tglPulangSudahDiproses && !$hariKamarDikonfirmasi)
                <div class="flex flex-wrap justify-end gap-2">
                    <x-secondary-button type="button"
                        x-on:click="$dispatch('administrasi-ri-goto-tab', { tab: 'RiRoom' })">
                        Buka tab Kamar
                    </x-secondary-button>
                    <x-primary-button wire:click="konfirmasiHariKamar" wire:loading.attr="disabled" wire:target="konfirmasiHariKamar">
                        <x-ikon nama="setujui" />
                        Hari kamar sudah benar — lanjut
                    </x-primary-button>
                </div>
            @endif
        </div>

    @endif

    {{-- TAGIHAN — langkah 3 saat proses; saat terkunci tampil sebagai tagihan final --}}
    <div class="space-y-2">
        @if (!$isFormLocked)
            <div class="flex flex-wrap items-center gap-2 px-1">
                <span class="inline-flex items-center justify-center w-6 h-6 text-xs font-bold text-white rounded-full
                    {{ $siapBayar ? 'bg-brand-green dark:bg-brand-lime dark:text-gray-900' : 'bg-gray-300' }}">
                    3
                </span>
                <h4 class="text-sm font-semibold text-body dark:text-gray-300">Tagihan Akhir</h4>
                @if (!$siapBayar)
                    <span class="text-xs text-muted-soft italic">— angka masih sementara sampai langkah 1 &amp; 2 selesai</span>
                @endif
            </div>
        @endif
    <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">
        <h4 class="mb-3 text-xs font-semibold tracking-wide text-muted uppercase dark:text-gray-400">Rincian Tagihan</h4>
        <div class="grid grid-cols-4 gap-2 mb-3 md:grid-cols-6 xl:grid-cols-8">
            @foreach ([
                ['label' => 'Visit',        'value' => $sumRiVisit],
                ['label' => 'Konsul',        'value' => $sumRiKonsul],
                ['label' => 'Jasa Medis',    'value' => $sumRiJasaMedis],
                ['label' => 'Jasa Dokter',   'value' => $sumRiJasaDokter],
                ['label' => 'Laborat',       'value' => $sumRiLab],
                ['label' => 'Radiologi',     'value' => $sumRiRad],
                ['label' => 'Kamar',         'value' => $sumRiRoom + $sumRiCService + $sumRiPerawatan],
                ['label' => 'Lain-Lain',     'value' => $sumRiLainLain],
                ['label' => 'Tindakan Operasi',  'value' => $sumRiOk],
                ['label' => 'Bon Resep',     'value' => $sumRiBonResep],
                ['label' => 'Obat Pinjam',   'value' => $sumRiObatPinjam],
                ['label' => 'Trf UGD/RJ',    'value' => $sumRiTrfUgdRj],
                // Dulu satu baris 'Admin' = gabungan keduanya (mis. Rp 75.000) — rancu, tak
                // bisa ditelusuri pasien maupun petugas. Dijabarkan sesuai master
                // rsmst_parameters: par_id=2 "ADMIN STATUS RI" & par_id=3 "ADMIN USIA 14+".
                ['label' => 'Admin RI',      'value' => $sumAdminStatus],
                ['label' => 'Admin Usia 14+', 'value' => $sumAdminAge],
                ['label' => 'Rtn Obat (-)',  'value' => $sumRiRtnObat],
            ] as $item)
                <div class="px-2.5 py-2 bg-canvas border border-hairline rounded-xl dark:bg-gray-900 dark:border-gray-700">
                    <p class="text-xs text-muted dark:text-gray-400 mb-0.5 truncate">{{ $item['label'] }}</p>
                    <p class="text-xs font-semibold text-ink dark:text-gray-200 tabular-nums">
                        Rp {{ number_format($item['value']) }}
                    </p>
                </div>
            @endforeach
        </div>

        {{-- Ringkasan — dibaca dari atas ke bawah: Subtotal → Diskon → Total → Dibayar → Sisa --}}
        <div class="grid items-start grid-cols-1 gap-4 xl:grid-cols-[28rem_minmax(0,1fr)]">
        <dl class="w-full max-w-md divide-y divide-hairline dark:divide-gray-700">

            <div class="flex items-center justify-between gap-4 py-2.5">
                <dt class="text-base text-muted dark:text-gray-400">Subtotal Biaya</dt>
                <dd class="text-2xl font-bold text-ink dark:text-gray-100">Rp {{ number_format($totalAll) }}</dd>
            </div>

            <div class="flex items-center justify-between gap-4 py-2.5">
                <dt class="text-base font-semibold text-amber-700 dark:text-amber-400">
                    Diskon @if (!$isFormLocked)
                        <span class="text-xs font-normal opacity-70">(dapat diubah)</span>
                    @endif
                </dt>
                <dd class="w-48 text-right">
                    @if (!$isFormLocked)
                        <x-text-input-number wire:model="riDiskon" placeholder="0"
                            :error="$errors->has('riDiskon')" x-ref="inputDiskonRi" class="text-2xl font-bold" />
                    @else
                        <span class="text-2xl font-bold text-amber-700 dark:text-amber-300">Rp
                            {{ number_format($riDiskon) }}</span>
                    @endif
                </dd>
            </div>

            <div class="flex items-center justify-between gap-4 py-2.5">
                <dt class="text-base font-bold text-blue-700 dark:text-blue-300">Total Tagihan</dt>
                <dd class="text-2xl font-bold text-blue-700 dark:text-blue-300">Rp
                    {{ number_format($totalSetelahDiskon) }}</dd>
            </div>

            @if ($angsuranAwal > 0)
                <div class="flex items-center justify-between gap-4 py-2.5">
                    <dt class="text-base text-muted dark:text-gray-400">Angsuran Awal <span
                            class="text-xs font-normal opacity-70">(titipan selama dirawat)</span></dt>
                    <dd class="text-2xl font-bold text-ink dark:text-gray-100">Rp
                        {{ number_format($angsuranAwal) }}</dd>
                </div>
            @endif

            @if ($kelebihanTitipan > 0)
                {{-- Titipan > total: kelebihannya dikembalikan ke pasien (uang fisik keluar dari kas) --}}
                <div class="flex items-center justify-between gap-4 py-2.5">
                    <dt class="text-base font-bold text-amber-700 dark:text-amber-400">
                        Kelebihan Titipan <span class="text-xs font-normal opacity-70">(kembalikan ke pasien)</span>
                    </dt>
                    <dd class="text-2xl font-bold text-amber-700 dark:text-amber-300">
                        Rp {{ number_format($kelebihanTitipan) }}
                    </dd>
                </div>
            @else
                <div class="flex items-center justify-between gap-4 py-2.5">
                    <dt
                        class="text-base font-bold {{ $sisaTagihan > 0 ? 'text-error dark:text-rose-400' : 'text-success dark:text-success' }}">
                        Sisa Tagihan @if ($angsuranAwal > 0)
                            <span class="text-xs font-normal opacity-70">(uang yang ditagih saat pulang)</span>
                        @endif
                    </dt>
                    <dd
                        class="text-2xl font-bold {{ $sisaTagihan > 0 ? 'text-error dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300' }}">
                        Rp {{ number_format($sisaTagihan) }}
                    </dd>
                </div>
            @endif

        </dl>

        {{-- Rincian angsuran awal di samping ringkasan — hanya lihat; tambah/hapus di tab Angsuran Awal --}}
        @if (!empty($daftarAngsuranAwal))
            <div class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center justify-between gap-2 px-4 py-3 border-b border-hairline dark:border-gray-700">
                    <h4 class="text-sm font-semibold text-body dark:text-gray-300">Rincian Angsuran Awal (Titipan)</h4>
                    <x-badge variant="gray">{{ count($daftarAngsuranAwal) }} transaksi</x-badge>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-xs font-semibold tracking-wide text-gray-600 uppercase dark:text-gray-300 bg-surface-soft dark:bg-gray-800/50">
                            <tr>
                                <th class="px-4 py-2">Tanggal</th>
                                <th class="px-4 py-2">Akun Kas</th>
                                <th class="px-4 py-2">Kasir</th>
                                <th class="px-4 py-2 text-right">Nominal</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                            @foreach ($daftarAngsuranAwal as $row)
                                <tr wire:key="kasir-ri-angsuran-{{ $row['ripay_no'] }}">
                                    <td class="px-4 py-1.5 whitespace-nowrap">
                                        <div class="font-mono text-sm text-muted dark:text-gray-400">{{ $row['ripay_date'] ?? '-' }}</div>
                                        <div class="text-xs text-muted dark:text-gray-400">No. {{ $row['ripay_no'] }} · Shift {{ $row['shift'] ?? '-' }}</div>
                                    </td>
                                    <td class="px-4 py-1.5">
                                        <div class="text-ink dark:text-gray-200">{{ $row['acc_name'] ?: '-' }}</div>
                                        <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row['acc_id'] ?? '-' }}</div>
                                    </td>
                                    <td class="px-4 py-1.5 text-muted dark:text-gray-400">{{ $row['emp_name'] ?: ($row['emp_id'] ?? '-') }}</td>
                                    <td class="px-4 py-1.5 font-semibold text-right text-ink dark:text-gray-200 whitespace-nowrap">
                                        Rp {{ number_format($row['ripay_bayar'] ?? 0) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <tr>
                                <td colspan="3" class="px-4 py-2.5 text-sm font-semibold text-muted dark:text-gray-400">Total Angsuran Awal</td>
                                <td class="px-4 py-2.5 text-sm font-bold text-right text-brand-green dark:text-brand-lime whitespace-nowrap">
                                    Rp {{ number_format($angsuranAwal) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                {{-- Panduan aturan angsuran awal — panel biru-info baku (collapsible, default tertutup) --}}
                <div x-data="{ open: false }"
                    class="m-4 overflow-hidden border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                    <button type="button" @click="open = !open"
                        class="flex items-center justify-between w-full px-3 py-2 text-sm font-semibold text-blue-900 transition-colors hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-900/30">
                        <span class="flex items-center gap-2">
                            <svg class="w-4 h-4 text-blue-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            Aturan Angsuran Awal saat Pulang
                        </span>
                        <svg class="w-4 h-4 text-blue-600 transition-transform" :class="open ? 'rotate-180' : ''" fill="none"
                            stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <div x-show="open" x-collapse class="px-3 pb-3 text-xs text-blue-900 dark:text-blue-200">
                        <ul class="ml-4 space-y-1 list-disc">
                            <li><strong>Cara sistem mencatat</strong> — saat pasien pulang, sistem otomatis menganggap titipan
                                Rp {{ number_format($angsuranAwal) }} <em>dikembalikan dulu</em> ke pasien, lalu pasien
                                <em>membayar seluruh tagihan</em> Rp {{ number_format($totalSetelahDiskon) }}.</li>
                            <li><strong>Karena itu Nominal Bayar diisi TOTAL tagihan</strong>
                                (Rp {{ number_format($totalSetelahDiskon) }}), <u>bukan</u> sisa setelah dipotong titipan.
                                Tombol <em>Isi total</em> mengisinya otomatis.</li>
                            <li><strong>Uang yang benar-benar diminta dari pasien</strong> hanya total − titipan
                                @if ($kelebihanTitipan > 0)
                                    — di sini titipan lebih besar, jadi kasir <strong>mengembalikan Rp {{ number_format($kelebihanTitipan) }}</strong> ke pasien.
                                @else
                                    = <strong>Rp {{ number_format($sisaTagihan) }}</strong>. Titipan sudah masuk kas sejak dibayar, jadi tidak ditagih lagi.
                                @endif
                            </li>
                            <li><strong>Nominal di bawah titipan ditolak</strong> — kas akan tercatat lebih kecil dari uang yang sudah diterima.</li>
                            <li><strong>Bayar kurang dari total = BON</strong> — piutang = total − nominal (titipan sudah termasuk di nominal).</li>
                            <li><strong>Tambah / hapus titipan</strong> di tab <em>Angsuran Awal</em> selama pasien masih dirawat;
                                hapus hanya Supervisor Tu / Admin. Setelah pulang terkunci.</li>
                        </ul>
                    </div>
                </div>
            </div>
        @endif
        </div>

        @error('riDiskon')
            <x-input-error :messages="$message" class="mt-1" />
        @enderror
    </div>
    </div>

    @if (!$isFormLocked)
        {{-- LANGKAH 4 — PEMBAYARAN (aktif setelah langkah 1 & 2) --}}
        <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40"
            x-data
            x-on:focus-input-bayar-ri.window="$nextTick(() => {
                const fokus = () => {
                    const el = $refs.inputBayarRI;
                    if (!el || el === document.activeElement) return;
                    if (document.activeElement?.matches('input, select, textarea')) return;
                    el.focus();
                    el.select?.();
                };
                fokus();
                setTimeout(fokus, 150);
            })">

            <div class="flex items-center gap-2 mb-3">
                <span class="inline-flex items-center justify-center w-6 h-6 text-xs font-bold text-white rounded-full
                    {{ $siapBayar ? 'bg-brand-green dark:bg-brand-lime dark:text-gray-900' : 'bg-gray-300' }}">
                    4
                </span>
                <h4 class="text-sm font-semibold text-body dark:text-gray-300">Pembayaran Pasien Pulang</h4>
                @if (!$siapBayar)
                    <span class="text-xs text-muted-soft italic">— Selesaikan langkah 1 &amp; 2 terlebih dahulu</span>
                @endif
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-[16rem_18rem_13rem_auto] items-start gap-3">

                {{-- LOV Keterangan Keluar --}}
                <div
                    x-on:focus-lov-outs-kasir-ri.window="$nextTick(() => $el.querySelector('input')?.focus())">
                    <livewire:lov.outs.lov-outs target="outs-kasir-ri" label="Keterangan Keluar"
                        :initialOutNo="$outNo" :disabled="!$siapBayar"
                        wire:key="lov-outs-kasir-ri-{{ $riHdrNo }}-{{ $renderVersions['kasir-ri'] ?? 0 }}" />
                    <x-input-error :messages="$errors->get('outNo')" class="mt-1" />
                </div>

                {{-- LOV Akun Kas --}}
                <div
                    x-on:focus-lov-kas-kasir-ri.window="$nextTick(() => $el.querySelector('input')?.focus())">
                    <livewire:lov.kas.lov-kas target="kas-kasir-ri" tipe="ri" label="Akun Kas" :initialAccId="$accId"
                        wire:key="lov-kas-kasir-ri-{{ $riHdrNo }}-{{ $renderVersions['kasir-ri'] ?? 0 }}" />
                    <x-input-error :messages="$errors->get('accId')" class="mt-1" />
                </div>

                {{-- Input Bayar --}}
                <div>
                    <div class="flex items-center justify-between gap-2 mb-1">
                        <x-input-label :value="$angsuranAwal > 0 ? 'Nominal Bayar — TOTAL tagihan' : 'Nominal Bayar (Rp)'" />
                        @if ($siapBayar)
                            <button type="button" wire:click="isiBayarTotal"
                                class="text-xs font-semibold text-brand-green hover:underline dark:text-brand-lime"
                                title="Isi dengan total tagihan Rp {{ number_format($totalSetelahDiskon) }}">
                                Isi total
                            </button>
                        @endif
                    </div>
                    <x-text-input-number wire:model="bayar" placeholder="0"
                        wire:key="{{ $this->renderKey('kasir-ri', 'bayar') }}"
                        :error="$errors->has('bayar')"
                        :disabled="!$siapBayar"
                        x-ref="inputBayarRI"
                        x-on:keydown.enter.prevent="$el.blur(); $wire.postTransaksi()" />
                    <x-input-error :messages="$errors->get('bayar')" class="mt-1" />
                </div>

                {{-- Tombol Post (Proses Pulang) — Admin, Tu --}}
                @can('kasir.ri.posting')
                <div class="pt-6">
                    <x-primary-button wire:click="postTransaksi" wire:loading.attr="disabled"
                        wire:target="postTransaksi"
                        :disabled="!$siapBayar">
                        <span wire:loading.remove wire:target="postTransaksi" class="inline-flex items-center gap-2"><x-ikon nama="proses" /> Proses Pulang</span>
                        <span wire:loading wire:target="postTransaksi"><x-loading /></span>
                    </x-primary-button>
                </div>
                @endcan

            </div>

            {{-- Ada angsuran awal: Nominal Bayar = TOTAL tagihan, bukan sisa (aturan jurnal: titipan
                 dianggap dikembalikan seluruhnya saat pulang, lalu pelunasan dicatat penuh). --}}
            @if ($siapBayar && $angsuranAwal > 0)
                <div class="max-w-2xl px-3 py-2 mt-3 text-xs border rounded-xl text-blue-800 bg-blue-50 border-blue-200 dark:text-blue-200 dark:bg-blue-900/20 dark:border-blue-800">
                    Pasien punya angsuran awal <strong>Rp {{ number_format($angsuranAwal) }}</strong>.
                    Isi Nominal Bayar dengan <strong>TOTAL tagihan (Rp {{ number_format($totalSetelahDiskon) }})</strong>, bukan sisanya —
                    sistem menganggap titipan dikembalikan dulu, lalu pasien membayar seluruh tagihan.
                    @if ($kelebihanTitipan > 0)
                        Titipan melebihi tagihan: <strong>kembalikan Rp {{ number_format($kelebihanTitipan) }}</strong> ke pasien.
                    @else
                        Uang yang diterima dari pasien sekarang: <strong>Rp {{ number_format($sisaTagihan) }}</strong>.
                    @endif
                </div>
            @endif

            {{-- Hasil dari nominal yang diketik: kurang (jadi bon) / pas / kembalian — dibanding TOTAL --}}
            @if ($siapBayar && (int) ($bayar ?? 0) > 0)
                @php $selisih = (int) ($bayar ?? 0) - $totalSetelahDiskon; @endphp
                <dl class="max-w-md mt-3 border-t border-hairline dark:border-gray-700">
                    <div class="flex items-center justify-between gap-4 py-2.5">
                        @if ($selisih < 0)
                            <dt class="text-base font-bold text-error dark:text-rose-400">Kurang Bayar (jadi Bon)</dt>
                            <dd class="text-2xl font-bold text-error dark:text-rose-300">Rp
                                {{ number_format(abs($selisih)) }}</dd>
                        @elseif ($selisih === 0)
                            <dt class="text-base font-bold text-success dark:text-success">Pas — Lunas</dt>
                            <dd class="text-2xl font-bold text-emerald-700 dark:text-emerald-300">Rp 0</dd>
                        @else
                            <dt class="text-base font-bold text-success dark:text-success">Kembalian</dt>
                            <dd class="text-2xl font-bold text-emerald-700 dark:text-emerald-300">Rp
                                {{ number_format($kembalian) }}</dd>
                        @endif
                    </div>
                </dl>
            @endif

            {{-- Badge status pembayaran --}}
            @if ($siapBayar)
                @if ((int) ($bayar ?? 0) >= $totalSetelahDiskon)
                    <div class="flex items-center gap-1.5 mt-3">
                        <svg class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span class="text-xs font-semibold text-success dark:text-success">
                            Pembayaran akan diproses sebagai LUNAS{{ (int) $totalSetelahDiskon === 0 ? ' (BPJS / tidak ada tagihan)' : '' }}
                        </span>
                    </div>
                @else
                    <div class="flex items-center gap-1.5 mt-3">
                        <svg class="w-4 h-4 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span class="text-xs font-semibold text-amber-700 dark:text-amber-400">
                            Pembayaran akan diproses sebagai BON/HUTANG (masuk piutang pasien)
                        </span>
                    </div>
                @endif
            @endif

        </div>

        {{-- BATAL INAP — terpisah dari alur bayar supaya tak tertekan saat memproses pulang --}}
        @if ($riStatus === 'I')
            @can('kasir.ri.batalInap')
                <div class="p-4 border border-red-200 rounded-2xl bg-red-50/40 dark:border-red-900/40 dark:bg-red-900/10">
                    <p class="mb-2 text-xs text-muted dark:text-gray-400">
                        Batalkan pendaftaran inap (status jadi <span class="font-semibold">Batal/F</span>).
                        Hanya bila belum ada transaksi &amp; bukan dari transfer.
                    </p>
                    <x-confirm-button variant="danger" :action="'batalInap()'" title="Batal Inap"
                        message="Batalkan pendaftaran inap ini? Status akan menjadi BATAL (F). Aksi hanya berhasil jika RI belum punya transaksi apa pun."
                        confirmText="Ya, batal inap" cancelText="Batal">
                        <x-ikon nama="batalkan" />
                        Batal Inap
                    </x-confirm-button>
                </div>
            @endcan
        @endif
    @endif

    {{-- TABEL RIWAYAT PAYMENT FINAL --}}
    <div class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
        <div class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
            <h3 class="text-sm font-semibold text-body dark:text-gray-300">Riwayat Pembayaran Pulang</h3>
            @php $payments = DB::table('rstxn_ripaymentpdtls as p')->leftJoin('acmst_accounts as a', 'a.acc_id', '=', 'p.acc_id')->where('p.rihdr_no', $riHdrNo)->orderBy('p.ripay_date')->get(['p.*', 'a.acc_name']); @endphp
            <x-badge variant="gray">{{ $payments->count() }} transaksi</x-badge>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300 bg-surface-soft dark:bg-gray-800/50">
                    <tr>
                        <th class="px-4 py-3">Tanggal</th>
                        <th class="px-4 py-3">Akun Kas</th>
                        <th class="px-4 py-3">Kasir</th>
                        <th class="px-4 py-3 text-right">Nominal</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                    @forelse ($payments as $pay)
                        <tr wire:key="kasir-ri-pay-{{ $pay->ripay_no ?? $loop->index }}" class="transition hover:bg-surface-soft dark:hover:bg-gray-800/40">
                            <td class="px-4 py-1.5 text-muted dark:text-gray-400 whitespace-nowrap">
                                {{ Carbon::parse($pay->ripay_date)->format('d/m/Y H:i:s') }}
                            </td>
                            <td class="px-4 py-1.5">
                                <div class="text-ink dark:text-gray-200">{{ $pay->acc_name ?: '-' }}</div>
                                <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $pay->acc_id ?? '-' }}</div>
                            </td>
                            <td class="px-4 py-1.5 text-muted dark:text-gray-400">
                                {{ $pay->emp_id ?? '-' }}
                            </td>
                            <td class="px-4 py-1.5 font-semibold text-right text-ink dark:text-gray-200 whitespace-nowrap">
                                Rp {{ number_format($pay->ripay_bayar) }}
                            </td>
                        </tr>
                    @empty
                        <x-baris-kosong :kolom="4" pesan="Belum ada riwayat pembayaran pulang" />
                    @endforelse
                </tbody>
                @if ($payments->isNotEmpty())
                    <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                        <tr>
                            <td colspan="3" class="px-4 py-3 text-sm font-semibold text-muted dark:text-gray-400">
                                Total Dibayar
                            </td>
                            <td class="px-4 py-3 text-sm font-bold text-right text-brand-green dark:text-brand-lime">
                                Rp {{ number_format($payments->sum('ripay_bayar')) }}
                            </td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

</div>

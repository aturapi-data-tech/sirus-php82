<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\BPJS\AntrianTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\BookingMandiriUmum;

new class extends Component {
    use WithPagination, WithRenderVersioningTrait, EmrRJTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['booking-rj-toolbar'];

    /* ─── Filter ─── */
    public string $filterMode = 'tanggal'; // 'semua' | 'tanggal' | 'bulan'
    public string $filterBulan = '';
    public string $filterTanggal = '';
    public string $filterStatus = '';
    /** '' semua | 'JKN' Mobile JKN | 'UMUM' Pendaftaran Mandiri pasien umum */
    public string $filterSumber = '';
    public string $filterDrId = '';
    public string $filterDrName = '';
    public string $filterKdDrBpjs = '';
    public string $searchKeyword = '';
    public int $itemsPerPage = 100;

    /* ─── Status options ─── */
    public array $statusOptions = [['id' => '', 'label' => 'Semua'], ['id' => 'Belum', 'label' => 'Belum'], ['id' => 'Checkin', 'label' => 'Checkin'], ['id' => 'Batal', 'label' => 'Batal']];

    /* ─── Batal modal ─── */
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $batalNobooking = '';
    public string $batalKeterangan = '';

    /* ─── Cek BPJS modal ─── */
    public ?array $bpjsResult = null;
    public string $cekNobooking = '';

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        $this->filterBulan = Carbon::now(config('app.timezone'))->format('m/Y');
        $this->filterTanggal = Carbon::now(config('app.timezone'))->format('d/m/Y');
    }

    /* ─── Reset page on filter change ─── */
    public function updatedSearchKeyword(): void
    {
        $this->resetPage();
    }
    public function updatedFilterMode(): void
    {
        $this->resetPage();
    }
    public function updatedFilterBulan(): void
    {
        $this->resetPage();
    }
    public function updatedFilterTanggal(): void
    {
        $this->resetPage();
    }
    public function updatedFilterStatus(): void
    {
        $this->resetPage();
    }
    public function updatedFilterSumber(): void
    {
        $this->resetPage();
    }
    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    /* ===============================
     | LOV DOKTER
     =============================== */
    #[On('lov.selected.booking-rj-dokter')]
    public function onDokterSelected(?array $payload): void
    {
        if (!$payload) {
            $this->filterDrId = '';
            $this->filterDrName = '';
            $this->filterKdDrBpjs = '';
        } else {
            $this->filterDrId = $payload['dr_id'] ?? '';
            $this->filterDrName = $payload['dr_name'] ?? '';
            $this->filterKdDrBpjs = $payload['kd_dr_bpjs'] ?? '';
        }
        $this->resetPage();
    }

    public function clearDokter(): void
    {
        $this->filterDrId = '';
        $this->filterDrName = '';
        $this->filterKdDrBpjs = '';
        $this->resetPage();
        $this->incrementVersion('booking-rj-toolbar');
    }

    /* ===============================
     | RESET FILTERS
     =============================== */
    public function resetFilters(): void
    {
        $this->filterMode = 'tanggal';
        $this->filterBulan = Carbon::now(config('app.timezone'))->format('m/Y');
        $this->filterTanggal = Carbon::now(config('app.timezone'))->format('d/m/Y');
        $this->filterStatus = '';
        $this->filterSumber = '';
        $this->filterDrId = '';
        $this->filterDrName = '';
        $this->filterKdDrBpjs = '';
        $this->searchKeyword = '';
        $this->resetPage();
        $this->incrementVersion('booking-rj-toolbar');
    }

    /* ===============================
     | SET STATUS — Belum only (reset)
     =============================== */
    #[Authorize('rj.booking.ubah')]
    public function setStatus(string $nobooking, string $status): void
    {
        DB::table('referensi_mobilejkn_bpjs')
            ->where('nobooking', $nobooking)
            ->update(['status' => $status]);

        $this->dispatch('toast', type: 'success', message: "Status booking diubah ke {$status}.");
        unset($this->bookingData);
    }

    /* ===============================
     | CHECKIN — insert rstxn_rjhdrs + update_antrean BPJS
     =============================== */
    #[Authorize('rj.booking.tambah')] // checkin = membuat kunjungan RJ
    public function prosesCheckin(string $nobooking): void
    {
        $now = Carbon::now(config('app.timezone'));
        $waktuMs = $now->valueOf(); // milliseconds untuk BPJS

        // Fetch antrian
        $row = DB::table('referensi_mobilejkn_bpjs')->where('nobooking', $nobooking)->first();

        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data booking tidak ditemukan.');
            return;
        }

        if ($row->status === 'Batal') {
            $this->dispatch('toast', type: 'error', message: 'Antrian telah dibatalkan sebelumnya.');
            return;
        }
        if ($row->status === 'Checkin') {
            $this->dispatch('toast', type: 'error', message: 'Sudah checkin pada ' . $row->validasi);
            return;
        }

        // Validasi tanggal periksa harus hari ini
        if (!Carbon::parse($row->tanggalperiksa)->isToday()) {
            $this->dispatch('toast', type: 'error', message: "Tanggal periksa bukan hari ini, tetapi tgl {$row->tanggalperiksa}");
            return;
        }

        // Parse jampraktek "HH:mm-HH:mm"
        [$jammulai, $jamselesai] = explode('-', $row->jampraktek);
        $jammulai = trim($jammulai);
        $jamselesai = trim($jamselesai);

        // Validasi waktu checkin: paling cepat 1 jam sebelum mulai praktek
        $tanggalperiksaMulai = $row->tanggalperiksa . ' ' . $jammulai . ':00';
        $tanggalperiksaSelesai = $row->tanggalperiksa . ' ' . $jamselesai . ':00';

        $startCheckinAllowed = Carbon::createFromFormat('Y-m-d H:i:s', $tanggalperiksaMulai, config('app.timezone'))->subHour();
        $endCheckinAllowed = Carbon::createFromFormat('Y-m-d H:i:s', $tanggalperiksaSelesai, config('app.timezone'));

        if ($now->lt($startCheckinAllowed)) {
            $this->dispatch('toast', type: 'error', message: "Checkin minimal 1 jam sebelum pelayanan. Pelayanan dimulai pada: {$tanggalperiksaMulai}");
            return;
        }
        if ($now->gt($endCheckinAllowed)) {
            $this->dispatch('toast', type: 'error', message: "Checkin sudah expired, pelayanan telah berakhir pada: {$tanggalperiksaSelesai}");
            return;
        }

        // Booking Pendaftaran Mandiri pasien umum: klaim UM + tarif poli umum + antrean BPJS NON JKN.
        $bookingUmum = ($row->daftardariapp ?? '') === BookingMandiriUmum::SUMBER;

        // Konversi hari ke Indonesia untuk query scview_scpolis
        $hariMap = [
            'Sunday' => 'MINGGU',
            'Monday' => 'SENIN',
            'Tuesday' => 'SELASA',
            'Wednesday' => 'RABU',
            'Thursday' => 'KAMIS',
            'Friday' => 'JUMAT',
            'Saturday' => 'SABTU',
        ];
        $hari = $hariMap[Carbon::parse($row->tanggalperiksa)->dayName] ?? strtoupper(Carbon::parse($row->tanggalperiksa)->dayName);

        // Cek kuota jadwal dokter-poli
        $cekQuota = DB::table('scview_scpolis')
            ->select('kuota', 'mulai_praktek', 'selesai_praktek', 'poli_id', 'dr_id', 'poli_desc', 'dr_name', 'shift')
            ->where('kd_poli_bpjs', $row->kodepoli)
            ->where('kd_dr_bpjs', $row->kodedokter)
            ->where('day_desc', $hari)
            ->where('mulai_praktek', $jammulai . ':00')
            ->where('selesai_praktek', $jamselesai . ':00')
            ->first();

        if (!$cekQuota) {
            $this->dispatch('toast', type: 'error', message: 'Jadwal dokter di poli tersebut tidak ditemukan.');
            return;
        }

        $cekDaftar = DB::table('rsview_rjkasir')
            ->where('kd_poli_bpjs', $row->kodepoli)
            ->where('kd_dr_bpjs', $row->kodedokter)
            ->where('rj_status', '!=', 'F')
            ->where(DB::raw("to_char(rj_date,'dd/mm/yyyy')"), Carbon::parse($row->tanggalperiksa)->format('d/m/Y'))
            ->count();

        if ($cekQuota->kuota - $cekDaftar <= 0) {
            $this->dispatch('toast', type: 'error', message: "Quota Poli {$cekQuota->poli_desc} Dokter {$cekQuota->dr_name} penuh.");
            return;
        }

        // ── Idempotency guard: cegah double-checkin untuk nobooking yang sama ──
        $existingRj = DB::table('rstxn_rjhdrs')->where('nobooking', $nobooking)->first();
        if ($existingRj) {
            $this->dispatch('toast', type: 'warning', message: "Booking sudah pernah di-checkin (rj_no: {$existingRj->rj_no}).");
            // Sinkronkan status referensi kalau entah kenapa masih Belum
            if ($row->status !== 'Checkin') {
                DB::table('referensi_mobilejkn_bpjs')->where('nobooking', $nobooking)->update([
                    'status' => 'Checkin',
                    'validasi' => $now->format('Y-m-d H:i:s'),
                ]);
                unset($this->bookingData);
            }
            return;
        }

        // ── Guard pendaftaran ganda: pasien sudah didaftar di loket (Daftar RJ, ...RSIM)
        //    ke dokter yang sama hari ini → checkin booking akan membuat kunjungan kedua.
        //    Dicek ulang di dalam lock sebelum insert.
        $rjNoTerdaftar = $this->cekSudahTerdaftarRj((string) $row->norm, $cekQuota->dr_id, $row->tanggalperiksa);
        if ($rjNoTerdaftar) {
            $this->dispatch('toast', type: 'error', message: "Pasien sudah terdaftar di dokter yang sama hari ini (No. RJ {$rjNoTerdaftar}). Checkin dibatalkan agar tidak terdaftar dua kali.", title: 'Pendaftaran Ganda', duration: 8000);
            return;
        }

        // No antrian mengikuti nomor yang ditetapkan saat booking
        $noAntrian = (int) $row->angkaantrean;
        $nomorAntrean = (string) $row->nomorantrean;
        $rjDateStr = $now->format('Y-m-d H:i:s');

        // Shift dari rstxn_shiftctls berdasarkan jam checkin realtime
        $shiftRow = DB::table('rstxn_shiftctls')
            ->whereRaw('? BETWEEN shift_start AND shift_end', [$now->format('H:i:s')])
            ->first();
        $shift = (string) ($shiftRow->shift ?? $cekQuota->shift);

        // Admin prices dari master dokter — booking selalu klaim 'JM' (BPJS) + pass_status 'O',
        // jadi pakai poli_price_bpjs & rj_admin 0 (selain pass_status N). Konsisten dengan
        // recomputeAdminPrices() di daftar-rj-actions agar DB header tidak NULL/0 saat checkin.
        $adminPrices = $this->fetchAdminPricesBpjsBooking($cekQuota->dr_id, $bookingUmum);

        $rjNo = null;
        try {
            // Atomic: insert rjhdrs + update referensi dalam 1 transaction, di bawah lock
            // yang sama dengan simpan Daftar RJ (lock:rjno-seq) agar loket & checkin mengantre.
            $rjNo = Cache::lock('lock:rjno-seq', 15)->block(5, fn() => DB::transaction(function () use ($nobooking, $row, $cekQuota, $noAntrian, $nomorAntrean, $rjDateStr, $shift, $now, $adminPrices, $bookingUmum) {
                // Re-check status di dalam transaction (race-safe)
                $freshRow = DB::table('referensi_mobilejkn_bpjs')
                    ->where('nobooking', $nobooking)
                    ->lockForUpdate()
                    ->first();
                if (!$freshRow || $freshRow->status !== 'Belum') {
                    throw new \RuntimeException('Status booking sudah berubah (mungkin sudah di-checkin atau dibatalkan oleh proses lain).');
                }

                // Re-check rjhdrs di dalam transaction
                if (DB::table('rstxn_rjhdrs')->where('nobooking', $nobooking)->exists()) {
                    throw new \RuntimeException('Booking sudah di-checkin oleh proses lain.');
                }

                $rjNoTerdaftar = $this->cekSudahTerdaftarRj((string) $row->norm, $cekQuota->dr_id, $row->tanggalperiksa);
                if ($rjNoTerdaftar) {
                    throw new \RuntimeException("Pasien sudah terdaftar di dokter yang sama hari ini (No. RJ {$rjNoTerdaftar}).");
                }

                // Hitung rj_no baru di dalam lock
                $rjNoNew = DB::table('rstxn_rjhdrs')->selectRaw('nvl(max(rj_no) + 1, 1) as rjno_max')->value('rjno_max');

                DB::table('rstxn_rjhdrs')->insert([
                    'rj_no' => $rjNoNew,
                    'rj_date' => DB::raw("to_date('" . $rjDateStr . "', 'yyyy-mm-dd hh24:mi:ss')"),
                    'reg_no' => strtoupper($row->norm),
                    'nobooking' => $nobooking,
                    'no_antrian' => $noAntrian,
                    'klaim_id' => $bookingUmum ? 'UM' : 'JM',
                    'poli_id' => $cekQuota->poli_id,
                    'dr_id' => $cekQuota->dr_id,
                    'shift' => $shift,
                    'txn_status' => 'A',
                    'rj_status' => 'A',
                    'erm_status' => 'A',
                    'pass_status' => 'O',
                    'cek_lab' => '0',
                    'sl_codefrom' => '02',
                    'kunjungan_internal_status' => $row->jeniskunjungan == 2 ? '1' : '0',
                    'waktu_masuk_pelayanan' => DB::raw("to_date('" . $rjDateStr . "', 'yyyy-mm-dd hh24:mi:ss')"),
                    'rs_admin' => $adminPrices['rs_admin'],
                    'rj_admin' => $adminPrices['rj_admin'],
                    'poli_price' => $adminPrices['poli_price'],
                ]);

                DB::table('referensi_mobilejkn_bpjs')
                    ->where('nobooking', $nobooking)
                    ->update([
                        'status' => 'Checkin',
                        'validasi' => $now->format('Y-m-d H:i:s'),
                        'nomorantrean' => $nomorAntrean,
                        'angkaantrean' => $noAntrian,
                    ]);

                return $rjNoNew;
            }));
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal checkin: ' . $e->getMessage());
            return;
        }

        try {

            // Booking Mandiri Umum bisa ke poli non-spesialis: antrean BPJS hanya untuk poli spesialis,
            // sama dengan loket (daftar-rj-actions). Booking Mobile JKN selalu dikirim.
            $kirimAntreanBpjs = !$bookingUmum || DB::table('rsmst_polis')->where('poli_id', $cekQuota->poli_id)->where('spesialis_status', '1')->exists();
            $tambahCode = '';
            $taskId3Code = '';

            if ($kirimAntreanBpjs) {
                // ── 1. Tambah Antrean BPJS ──
                try {
                    $dataAntrian = [
                        'kodebooking' => $nobooking,
                        'jenispasien' => $bookingUmum ? 'NON JKN' : 'JKN',
                        'nomorkartu' => $bookingUmum ? '' : $row->nomorkartu,
                        'nik' => $row->nik,
                        'nohp' => $row->nohp,
                        'kodepoli' => $row->kodepoli,
                        'namapoli' => $cekQuota->poli_desc,
                        'pasienbaru' => 0,
                        'norm' => strtoupper($row->norm),
                        'tanggalperiksa' => $row->tanggalperiksa,
                        'kodedokter' => $row->kodedokter,
                        'namadokter' => $cekQuota->dr_name,
                        'jampraktek' => $jammulai . '-' . $jamselesai,
                        'jeniskunjungan' => $row->jeniskunjungan,
                        'nomorreferensi' => $row->nomorreferensi ?? '',
                        'nomorantrean' => $nomorAntrean,
                        'angkaantrean' => $noAntrian,
                        'estimasidilayani' => $row->estimasidilayani,
                        'sisakuotajkn' => $cekQuota->kuota - $noAntrian,
                        'kuotajkn' => $cekQuota->kuota,
                        'sisakuotanonjkn' => $cekQuota->kuota - $noAntrian,
                        'kuotanonjkn' => $cekQuota->kuota,
                        'keterangan' => 'Peserta harap 30 menit lebih awal guna pencatatan administrasi.',
                    ];
                    $responseTambah = AntrianTrait::tambah_antrean($dataAntrian)->getOriginalContent();
                    $tambahCode = $responseTambah['metadata']['code'] ?? '';

                    // Ditolak tanpa exception (mis. No HP kosong → kode 201): beri tahu petugas, kunjungan tetap terdaftar.
                    if (!in_array((int) $tambahCode, [200, 208], true)) {
                        $alasanDitolak = blank($row->nohp)
                            ? 'No HP pasien kosong. Lengkapi No HP di Master Pasien, lalu buka dan simpan ulang kunjungan ini di Daftar RJ.'
                            : ($responseTambah['metadata']['message'] ?? 'tidak ada keterangan dari BPJS.');
                        $this->dispatch('toast', type: 'warning', message: "Kunjungan terdaftar, tetapi antrean BPJS tidak terkirim: {$alasanDitolak}", title: 'Antrean BPJS', duration: 10000);
                    }
                } catch (\Exception $e) {
                    $this->dispatch('toast', type: 'warning', message: 'Gagal tambah antrean BPJS: ' . $e->getMessage());
                }

                // ── 2. Task ID 3 (mulai pelayanan / checkin) ──
                // Task 1 & 2 tidak dipush di sini — itu untuk pendaftaran pasien baru
                // (regDate & regDateStore), dipush oleh daftar-rj-actions saat save
                try {
                    $response3 = AntrianTrait::update_antrean($nobooking, 3, $waktuMs, '')->getOriginalContent();
                    $taskId3Code = $response3['metadata']['code'] ?? '';
                } catch (\Exception $e) {
                    $this->dispatch('toast', type: 'warning', message: 'Gagal push task 3 BPJS: ' . $e->getMessage());
                }
            }

            // ── 3. Simpan datadaftarpolirj_json ──
            $dataDaftarPoliRJ = $this->findDataRJ($rjNo);
            $dataDaftarPoliRJ['taskIdPelayanan']['tambahPendaftaran'] = $tambahCode;
            $dataDaftarPoliRJ['taskIdPelayanan']['taskId3'] = $now->format('d/m/Y H:i:s');
            $dataDaftarPoliRJ['taskIdPelayanan']['taskId3Status'] = $taskId3Code;
            $dataDaftarPoliRJ['noReferensi'] = $row->nomorreferensi ?? '';
            $dataDaftarPoliRJ['kunjunganId'] = (string) $row->jeniskunjungan;
            $dataDaftarPoliRJ['kunjunganInternalStatus'] = $row->jeniskunjungan == 2 ? '1' : '0';
            $this->updateJsonRJ($rjNo, $dataDaftarPoliRJ);

            $this->dispatch('toast', type: 'success', message: "Checkin berhasil. Antrian: {$nomorAntrean}");
            unset($this->bookingData);
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $e->getMessage());
        }
    }

    /**
     * rj_no kunjungan pasien yang sudah ada di dokter + tanggal yang sama (non-KR, rj_status bukan 'F' batal),
     * null bila belum. Semantik sama dengan cekSudahTerdaftarRj() di AntrolBPJSController
     * (checkin JKN Mobile) dan cekDuplikatPendaftaran() di daftar-rj-actions.
     */
    private function cekSudahTerdaftarRj(string $regNo, string $drId, string $tanggalperiksa): ?string
    {
        $rjNo = DB::table('rstxn_rjhdrs')
            ->where('reg_no', strtoupper($regNo))
            ->where('dr_id', $drId)
            ->whereRaw("NVL(rj_status,'A') != 'F'")
            ->whereRaw("NVL(klaim_id,'UM') != 'KR'")
            ->whereRaw("to_char(rj_date,'yyyy-mm-dd') = ?", [$tanggalperiksa])
            ->value('rj_no');

        return $rjNo ? (string) $rjNo : null;
    }

    /**
     * Ambil admin prices untuk pasien booking (pass_status O). Mirror logic
     * recomputeAdminPrices() di daftar-rj-actions: booking JKN (klaim JM) → poli_price_bpjs,
     * booking Pendaftaran Mandiri umum (klaim UM) → poli_price.
     */
    private function fetchAdminPricesBpjsBooking(string $drId, bool $bookingUmum = false): array
    {
        $dokter = DB::table('rsmst_doctors')
            ->select('rs_admin', 'poli_price', 'poli_price_bpjs')
            ->where('dr_id', $drId)
            ->first();

        return [
            'rs_admin'   => (int) ($dokter->rs_admin ?? 0),
            'rj_admin'   => 0, // pass_status 'O' → tidak charge admin OB
            'poli_price' => (int) ($bookingUmum ? ($dokter->poli_price ?? 0) : ($dokter->poli_price_bpjs ?? 0)),
        ];
    }

    /* ===============================
     | BATAL — Modal + BPJS API
     =============================== */
    #[Authorize('rj.booking.hapus')]
    public function openBatalModal(string $nobooking): void
    {
        $this->batalNobooking = $nobooking;
        $this->batalKeterangan = '';
        $this->dispatch('open-modal', name: 'batal-booking');
    }

    protected function rules(): array
    {
        return ['batalKeterangan' => 'required|min:3'];
    }

    protected function messages(): array
    {
        return [
            'batalKeterangan.required' => ':attribute wajib diisi.',
            'batalKeterangan.min' => ':attribute minimal :min karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['batalKeterangan' => 'Keterangan Batal'];
    }

    #[Authorize('rj.booking.hapus')]
    public function konfirmasiBatal(): void
    {
        $this->validate();

        // Booking umum belum dikirim ke BPJS sebelum check-in → batal cukup lokal.
        $sumberBooking = DB::table('referensi_mobilejkn_bpjs')->where('nobooking', $this->batalNobooking)->value('daftardariapp');
        if ($sumberBooking === BookingMandiriUmum::SUMBER) {
            DB::table('referensi_mobilejkn_bpjs')
                ->where('nobooking', $this->batalNobooking)
                ->where('status', 'Belum')
                ->update(['status' => 'Batal', 'keterangan_batal' => $this->batalKeterangan]);

            $this->dispatch('close-modal', name: 'batal-booking');
            $this->dispatch('toast', type: 'success', message: "Booking {$this->batalNobooking} berhasil dibatalkan.");
            $this->batalNobooking = '';
            $this->batalKeterangan = '';
            unset($this->bookingData);
            return;
        }

        try {
            $result = AntrianTrait::batal_antrean($this->batalNobooking, $this->batalKeterangan);
            $body = json_decode($result->getContent(), true);

            if (($body['metadata']['code'] ?? 0) === 200) {
                DB::table('referensi_mobilejkn_bpjs')
                    ->where('nobooking', $this->batalNobooking)
                    ->update([
                        'status' => 'Batal',
                        'keterangan_batal' => $this->batalKeterangan,
                    ]);

                $this->dispatch('close-modal', name: 'batal-booking');
                $this->dispatch('toast', type: 'success', message: "Booking {$this->batalNobooking} berhasil dibatalkan.");
                $this->batalNobooking = '';
                $this->batalKeterangan = '';
                unset($this->bookingData);
            } else {
                $msg = $body['metadata']['message'] ?? 'Gagal membatalkan booking ke BPJS.';
                $this->dispatch('toast', type: 'error', message: "BPJS: {$msg}");
            }
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CEK STATUS BPJS
     =============================== */
    public function cekStatusBpjs(string $nobooking): void
    {
        // Booking Pendaftaran Mandiri umum baru dikirim ke BPJS (NON JKN) saat Checkin.
        $booking = DB::table('referensi_mobilejkn_bpjs')->where('nobooking', $nobooking)->first(['status', 'daftardariapp']);
        if ($booking && $booking->daftardariapp === BookingMandiriUmum::SUMBER && $booking->status === 'Belum') {
            $this->dispatch('toast', type: 'warning', message: 'Booking Mandiri Umum belum dikirim ke BPJS — dikirim saat Checkin.');
            return;
        }

        try {
            $result = AntrianTrait::antrean_per_kodebooking($nobooking);
            $body = json_decode($result->getContent(), true);
            $this->bpjsResult = $body;
            $this->cekNobooking = $nobooking;
            $this->dispatch('open-modal', name: 'bpjs-status');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Error: ' . $e->getMessage());
        }
    }

    /* ===============================
     | QUERY (Computed)
     =============================== */
    #[Computed]
    public function bookingData()
    {
        // Kolom = yang DITAMPILKAN tabel saja; No HP, nomor kartu, kuota, alamat, dll. tak
        // ikut dikirim ke browser. Kolom pencarian (nik/nomorkartu) tetap dipakai di where.
        $query = DB::table('referensi_mobilejkn_bpjs as b')
            ->join('rsmst_pasiens as p', DB::raw('UPPER(b.norm)'), '=', 'p.reg_no')
            ->select([
                'b.nobooking',
                'b.norm',
                'b.nik',
                'b.kodepoli',
                DB::raw('(SELECT poli_desc FROM rsmst_polis WHERE kd_poli_bpjs = b.kodepoli AND ROWNUM = 1) AS poli_desc'),
                'b.pasienbaru',
                'b.kodedokter',
                DB::raw('(SELECT dr_name FROM rsmst_doctors WHERE kd_dr_bpjs = b.kodedokter AND ROWNUM = 1) AS dr_name'),
                DB::raw("TO_CHAR(TO_DATE(b.tanggalperiksa,'yyyy-mm-dd'),'dd/mm/yyyy') AS tanggalperiksa"),
                'b.jampraktek',
                'b.jeniskunjungan',
                'b.nomorantrean',
                'b.angkaantrean',
                'b.status',
                'b.daftardariapp',
                'b.keterangan_batal',
                DB::raw("TO_CHAR(TO_DATE(b.tanggalbooking,'yyyy-mm-dd hh24:mi:ss'),'dd/mm/yyyy hh24:mi') AS tanggalbooking"),
                'p.reg_name',
            ])
            ->whereIn(DB::raw('b.ROWID'), function ($sub) {
                $sub->from('referensi_mobilejkn_bpjs')->selectRaw('MIN(ROWID)')->groupBy('nobooking');
            });

        if (!empty($this->filterStatus)) {
            $query->where('b.status', $this->filterStatus);
        }

        if ($this->filterSumber === 'UMUM') {
            $query->where('b.daftardariapp', BookingMandiriUmum::SUMBER);
        } elseif ($this->filterSumber === 'JKN') {
            $query->whereRaw("NVL(b.daftardariapp, '-') != ?", [BookingMandiriUmum::SUMBER]);
        }

        if ($this->filterMode === 'bulan' && !empty($this->filterBulan)) {
            $query->where(DB::raw("TO_CHAR(TO_DATE(b.tanggalperiksa,'yyyy-mm-dd'),'mm/yyyy')"), $this->filterBulan);
        } elseif ($this->filterMode === 'tanggal' && !empty($this->filterTanggal)) {
            $query->where(DB::raw("TO_CHAR(TO_DATE(b.tanggalperiksa,'yyyy-mm-dd'),'dd/mm/yyyy')"), $this->filterTanggal);
        }

        if (!empty($this->filterKdDrBpjs)) {
            $query->where('b.kodedokter', $this->filterKdDrBpjs);
        }

        if (!empty($this->searchKeyword)) {
            $kw = strtoupper($this->searchKeyword);
            $query->where(function ($q) use ($kw) {
                $q->where(DB::raw('UPPER(b.nobooking)'), 'LIKE', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(b.norm)'), 'LIKE', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(b.nik)'), 'LIKE', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(p.reg_name)'), 'LIKE', "%{$kw}%")
                    ->orWhere(DB::raw('UPPER(b.nomorkartu)'), 'LIKE', "%{$kw}%");
            });
        }

        $query->orderBy('b.tanggalperiksa', 'asc')
            ->orderBy('b.kodedokter', 'asc')
            ->orderBy('b.tanggalbooking', 'asc');

        return $query->paginate($this->itemsPerPage);
    }
};
?>

<div>
    {{-- ═══════════ PAGE HEADER ═══════════ --}}
    <x-page-title
        title="Booking Rawat Jalan"
        subtitle="Daftar booking rawat jalan dari Mobile JKN dan Pendaftaran Mandiri pasien umum" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6">

            {{-- ═══════════ TOOLBAR ═══════════ --}}
            <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700"
                wire:key="{{ $this->renderKey('booking-rj-toolbar', []) }}">
                <div class="flex flex-wrap items-end gap-3">

                    {{-- Pencarian --}}
                    <div class="w-full sm:flex-1">
                        <x-input-label value="Pencarian" class="sr-only" />
                        <div class="relative mt-1">
                            <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>
                            <x-text-input wire:model.live.debounce.300ms="searchKeyword" class="block w-full pl-10"
                                placeholder="Cari No Booking / No MR / NIK / Nama / No Kartu..." />
                        </div>
                    </div>

                    {{-- Mode Filter Tanggal --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Filter" />
                        <x-select-input wire:model.live="filterMode" class="w-full mt-1 sm:w-32">
                            <option value="semua">Semua</option>
                            <option value="tanggal">Per Tanggal</option>
                            <option value="bulan">Per Bulan</option>
                        </x-select-input>
                    </div>

                    @if ($filterMode === 'bulan')
                        {{-- Bulan Periksa --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Bulan Periksa" />
                            <div class="relative mt-1">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                    <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <x-text-input wire:model.live="filterBulan" class="block w-full pl-10 sm:w-44"
                                    placeholder="mm/yyyy" />
                            </div>
                        </div>
                    @elseif ($filterMode === 'tanggal')
                        {{-- Tanggal Periksa --}}
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Tanggal Periksa" />
                            <div class="relative mt-1">
                                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                                    <svg class="w-4 h-4 text-body" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <x-text-input wire:model.live="filterTanggal" class="block w-full pl-10 sm:w-44"
                                    placeholder="dd/mm/yyyy" />
                            </div>
                        </div>
                    @endif

                    {{-- Status --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Status" />
                        <x-select-input wire:model.live="filterStatus" class="w-full mt-1 sm:w-36">
                            @foreach ($statusOptions as $opt)
                                <option value="{{ $opt['id'] }}">{{ $opt['label'] }}</option>
                            @endforeach
                        </x-select-input>
                    </div>

                    {{-- Sumber booking --}}
                    <div class="w-full sm:w-auto">
                        <x-input-label value="Sumber" />
                        <x-select-input wire:model.live="filterSumber" class="w-full mt-1 sm:w-40">
                            <option value="">Semua</option>
                            <option value="JKN">Mobile JKN</option>
                            <option value="UMUM">Mandiri Umum</option>
                        </x-select-input>
                    </div>

                    {{-- Filter Dokter --}}
                    <div class="w-full sm:w-auto">
                        <div class="w-72">
                            @if (empty($filterDrId))
                                <livewire:lov.dokter.lov-dokter target="booking-rj-dokter" label="Filter Dokter"
                                    placeholder="Ketik nama dokter..."
                                    wire:key="lov-dokter-booking-{{ $renderVersions['booking-rj-toolbar'] ?? 0 }}" />
                            @else
                                <div>
                                    <x-input-label value="Filter Dokter" />
                                    <div class="flex gap-2 items-center mt-1">
                                        <x-text-input :value="$filterDrName" disabled class="flex-1" />
                                        <button type="button" wire:click="clearDokter"
                                            class="shrink-0 px-2 py-2 text-muted-soft hover:text-red-500 transition">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M6 18L18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Right Actions --}}
                    <div class="flex items-center gap-2 ml-auto">
                        {{-- Tombol standar Refresh + Reset (komponen; tanpa label kolom) --}}
                        <x-toolbar-refresh-reset :label="null" />

                        <div class="w-28">
                            <x-select-input wire:model.live="itemsPerPage">
                                @foreach ([100, 200, 500, 1000] as $n)
                                    <option value="{{ $n }}">{{ $n }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                    </div>

                </div>
            </div>

            {{-- ═══════════ TABLE ═══════════ --}}
            <div
                class="mt-4 flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">

                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="min-w-full text-sm border-collapse">

                        <thead>
                            <tr
                                class="text-sm font-semibold tracking-wide text-left text-muted uppercase dark:text-gray-300">
                                <th class="sticky top-0 z-30 px-3 py-2 w-14 text-center bg-surface-soft dark:bg-gray-800 border-b border-hairline dark:border-gray-700">No</th>
                                <th class="sticky top-0 z-30 px-3 py-2 bg-surface-soft dark:bg-gray-800 border-b border-hairline dark:border-gray-700">Pasien</th>
                                <th class="sticky top-0 z-30 px-3 py-2 w-32 bg-surface-soft dark:bg-gray-800 border-b border-hairline dark:border-gray-700">Jam</th>
                                <th class="sticky top-0 z-30 px-3 py-2 bg-surface-soft dark:bg-gray-800 border-b border-hairline dark:border-gray-700">Booking</th>
                                <th class="sticky top-0 z-30 px-3 py-2 text-center w-64 bg-surface-soft dark:bg-gray-800 border-b border-hairline dark:border-gray-700">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            @php
                                $prevDate = null;
                                $prevDokter = null;
                            @endphp
                            @forelse ($this->bookingData as $i => $row)
                                @php
                                    $statusVariant = match ($row->status) {
                                        'Checkin' => 'success',
                                        'Batal' => 'danger',
                                        default => 'gray',
                                    };
                                    $dateChanged = $prevDate !== $row->tanggalperiksa;
                                    $dokterChanged = $dateChanged || $prevDokter !== $row->kodedokter;
                                    $tanggalLabel = $row->tanggalperiksa;
                                    // Booking Pendaftaran Mandiri umum: bukan rujukan BPJS & belum ada di BPJS sebelum Checkin.
                                    $bookingUmum = ($row->daftardariapp ?? '') === \App\Support\BookingMandiriUmum::SUMBER;
                                @endphp

                                @if ($dateChanged)
                                    <tr>
                                        <td colspan="5"
                                            class="sticky top-[34px] z-20 px-3 py-1.5 text-sm font-bold text-ink dark:text-gray-100 bg-gray-200 dark:bg-gray-700 border-y border-gray-300 dark:border-gray-600">
                                            <div class="flex items-center gap-2">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                </svg>
                                                {{ $tanggalLabel }}
                                            </div>
                                        </td>
                                    </tr>
                                @endif

                                @if ($dokterChanged)
                                    <tr>
                                        <td colspan="5"
                                            class="sticky top-[64px] z-10 px-3 py-1 text-xs font-semibold text-emerald-800 dark:text-emerald-200 bg-emerald-50 dark:bg-emerald-900/40 border-b border-emerald-200 dark:border-emerald-800">
                                            <div class="flex items-center gap-2">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M5.121 17.804A13.937 13.937 0 0112 16c2.5 0 4.847.655 6.879 1.804M15 10a3 3 0 11-6 0 3 3 0 016 0zm6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                                {{ $row->dr_name ?? $row->kodedokter }}
                                                <span class="text-muted dark:text-gray-400 font-normal">·
                                                    {{ $row->poli_desc ?? $row->kodepoli }}</span>
                                                @if (!empty($row->jampraktek))
                                                    <span class="text-muted dark:text-gray-400 font-normal">·
                                                        {{ $row->jampraktek }}</span>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endif

                                <tr
                                    class="transition bg-canvas dark:bg-gray-900 hover:bg-surface-soft dark:hover:bg-gray-800">

                                    {{-- NO ANTREAN --}}
                                    <td class="px-3 py-1.5 text-center align-middle">
                                        <div class="text-xl font-bold text-body dark:text-gray-200">
                                            {{ $row->angkaantrean ?? '-' }}
                                        </div>
                                    </td>

                                    {{-- PASIEN --}}
                                    <td class="px-3 py-1.5 align-middle">
                                        <div class="font-semibold text-brand dark:text-white truncate">
                                            {{ $row->reg_name }}
                                        </div>
                                        <div class="text-xs text-muted dark:text-gray-400 font-mono">
                                            {{ $row->norm }}
                                            @if (!empty($row->nik))
                                                · {{ $row->nik }}
                                            @endif
                                            @if ($row->pasienbaru === '1')
                                                · <span class="text-amber-600 dark:text-amber-400 font-semibold">BARU</span>
                                            @endif
                                            @if ($row->jeniskunjungan == 1 && !$bookingUmum)
                                                · <span class="text-brand dark:text-emerald-400 font-semibold">RUJUKAN</span>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- JAM --}}
                                    <td class="px-3 py-1.5 align-middle text-xs text-body dark:text-gray-300">
                                        {{ $row->jampraktek }}
                                    </td>

                                    {{-- BOOKING --}}
                                    <td class="px-3 py-1.5 align-middle">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-mono text-xs text-muted dark:text-gray-400">{{ $row->nobooking }}</span>
                                            <x-badge :variant="$statusVariant">{{ $row->status }}</x-badge>
                                            @if ($bookingUmum)
                                                <x-badge variant="purple">Mandiri Umum</x-badge>
                                            @endif
                                            @if (!empty($row->nomorantrean))
                                                <x-badge variant="alternative">{{ $row->nomorantrean }}</x-badge>
                                            @endif
                                            @if ($row->status === 'Batal' && !empty($row->keterangan_batal))
                                                <span class="text-xs text-red-500 dark:text-red-400 italic truncate max-w-[200px]">{{ $row->keterangan_batal }}</span>
                                            @endif
                                        </div>
                                        @if (!empty($row->tanggalbooking))
                                            <div class="text-[11px] text-muted dark:text-gray-400 mt-0.5">
                                                Daftar: <span class="font-mono">{{ $row->tanggalbooking }}</span>
                                            </div>
                                        @endif
                                    </td>

                                    {{-- AKSI --}}
                                    <td class="px-3 py-1.5 align-middle">
                                        <div class="flex items-center justify-center gap-1">

                                            {{-- Cek BPJS — booking Mandiri Umum baru ada di BPJS setelah Checkin --}}
                                            @if (!($bookingUmum && $row->status === 'Belum'))
                                            <button type="button"
                                                wire:click="cekStatusBpjs('{{ $row->nobooking }}')"
                                                wire:loading.attr="disabled"
                                                wire:target="cekStatusBpjs('{{ $row->nobooking }}')"
                                                title="Cek BPJS"
                                                class="inline-flex items-center justify-center gap-1 px-2 py-1 rounded-md text-xs font-medium
                                                       bg-blue-50 text-blue-700 hover:bg-blue-100 dark:bg-blue-900/30 dark:text-blue-400 dark:hover:bg-blue-900/50 transition">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                                Cek
                                            </button>
                                            @endif

                                            @if ($row->status !== 'Belum' && auth()->user()->can('rj.booking.ubah'))
                                                <button type="button"
                                                    wire:click="setStatus('{{ $row->nobooking }}', 'Belum')"
                                                    wire:loading.attr="disabled"
                                                    wire:target="setStatus('{{ $row->nobooking }}', 'Belum')"
                                                    title="Set Belum"
                                                    class="inline-flex items-center justify-center px-2 py-1 rounded-md text-xs font-medium
                                                           bg-surface-soft text-muted hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-gray-700 transition">
                                                    Reset
                                                </button>
                                            @endif

                                            @if ($row->status === 'Belum' && auth()->user()->can('rj.booking.tambah'))
                                                <button type="button"
                                                    wire:click="prosesCheckin('{{ $row->nobooking }}')"
                                                    wire:loading.attr="disabled"
                                                    wire:target="prosesCheckin('{{ $row->nobooking }}')"
                                                    title="Checkin"
                                                    class="inline-flex items-center justify-center gap-1 px-2 py-1 rounded-md text-xs font-medium
                                                           bg-emerald-100 text-emerald-700 hover:bg-emerald-200 dark:bg-emerald-900/30 dark:text-emerald-400 dark:hover:bg-emerald-900/50 transition">
                                                    <span wire:loading.remove
                                                        wire:target="prosesCheckin('{{ $row->nobooking }}')">Checkin</span>
                                                    <span wire:loading
                                                        wire:target="prosesCheckin('{{ $row->nobooking }}')">...</span>
                                                </button>
                                            @endif

                                            @if ($row->status === 'Belum' && auth()->user()->can('rj.booking.hapus'))
                                                <button type="button"
                                                    wire:click="openBatalModal('{{ $row->nobooking }}')"
                                                    title="Batal"
                                                    class="inline-flex items-center justify-center px-2 py-1 rounded-md text-xs font-medium
                                                           bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50 transition">
                                                    Batal
                                                </button>
                                            @endif

                                        </div>
                                    </td>

                                </tr>
                                @php
                                    $prevDate = $row->tanggalperiksa;
                                    $prevDokter = $row->kodedokter;
                                @endphp
                            @empty
                                <x-baris-kosong :kolom="5">
                                    Tidak ada data booking
                                    <span class="font-semibold">{{ $filterStatus ?: 'Semua Status' }}</span>
                                    @if ($filterMode === 'bulan')
                                    untuk bulan <span class="font-semibold font-mono">{{ $filterBulan }}</span>
                                    @elseif ($filterMode === 'tanggal')
                                    untuk tanggal <span class="font-semibold font-mono">{{ $filterTanggal }}</span>
                                    @endif
                                </x-baris-kosong>
                            @endforelse
                        </tbody>

                    </table>
                </div>

                {{-- Pagination --}}
                <div
                    class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                    {{ $this->bookingData->links() }}
                </div>

            </div>

        </div>
    </div>

    {{-- ═══════════ MODAL: BATAL BOOKING ═══════════ --}}
    <x-modal name="batal-booking" maxWidth="md">
        <div class="p-6">
            <div class="flex items-center gap-3 mb-4">
                <div class="flex items-center justify-center w-9 h-9 rounded-full bg-red-100 dark:bg-red-900/40">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor"
                        viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-base font-semibold text-ink dark:text-gray-100">Batalkan Booking</h3>
                    <p class="text-xs text-muted dark:text-gray-400 font-mono">{{ $batalNobooking }}</p>
                </div>
            </div>

            <div class="mb-4">
                <x-input-label value="Keterangan Batal" class="mb-1" />
                <textarea wire:model="batalKeterangan" rows="3" placeholder="Tulis alasan pembatalan..."
                    class="block w-full rounded-xl border border-gray-300 dark:border-gray-600 bg-canvas dark:bg-gray-800
                           text-sm text-body dark:text-gray-200 px-3 py-2 focus:ring-2 focus:ring-red-500 focus:border-transparent"></textarea>
                @error('batalKeterangan')
                    <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                @enderror
            </div>

            <p class="text-xs text-amber-600 dark:text-amber-400 mb-4">
                Pembatalan akan dikirim ke server BPJS. Pastikan keterangan diisi dengan benar.
            </p>

            <div class="flex justify-end gap-2">
                <x-secondary-button wire:click="$dispatch('close-modal', { name: 'batal-booking' })">
                    <x-ikon nama="batal" />
                    Batal
                </x-secondary-button>
                <button type="button" wire:click="konfirmasiBatal" wire:loading.attr="disabled"
                    wire:target="konfirmasiBatal"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-semibold
                           bg-red-600 text-white hover:bg-red-700 disabled:opacity-50 transition">
                    <span wire:loading.remove wire:target="konfirmasiBatal">Konfirmasi Batal</span>
                    <span wire:loading wire:target="konfirmasiBatal">Mengirim ke BPJS...</span>
                </button>
            </div>
        </div>
    </x-modal>

    {{-- ═══════════ MODAL: CEK STATUS BPJS ═══════════ --}}
    <x-modal name="bpjs-status" maxWidth="lg">
        <div class="p-6">
            <div class="flex items-center gap-3 mb-4">
                <div class="flex items-center justify-center w-9 h-9 rounded-full bg-blue-100 dark:bg-blue-900/40">
                    <svg class="w-5 h-5 text-blue-600 dark:text-blue-400" fill="none" stroke="currentColor"
                        viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-base font-semibold text-ink dark:text-gray-100">Status BPJS</h3>
                    <p class="text-xs text-muted dark:text-gray-400 font-mono">{{ $cekNobooking }}</p>
                </div>
            </div>

            @if ($bpjsResult)
                @php
                    $code = $bpjsResult['metadata']['code'] ?? '-';
                    $msg = $bpjsResult['metadata']['message'] ?? '-';
                    $resp = $bpjsResult['response'] ?? null;
                    $isOk = $code == 200;
                @endphp

                <div class="mb-3 flex items-center gap-2">
                    <x-badge :variant="$isOk ? 'success' : 'danger'">{{ $code }}</x-badge>
                    <span class="text-sm text-muted dark:text-gray-400">{{ $msg }}</span>
                </div>

                @if ($resp)
                    <div class="bg-surface-soft dark:bg-gray-800 rounded-xl p-4 overflow-x-auto">
                        <table class="w-full text-xs text-left">
                            @foreach ((array) $resp as $key => $val)
                                <tr class="border-b border-hairline-soft dark:border-gray-700 last:border-0">
                                    <td
                                        class="py-1.5 pr-4 font-semibold text-muted dark:text-gray-400 whitespace-nowrap">
                                        {{ $key }}</td>
                                    <td class="py-1.5 text-ink dark:text-gray-200 break-all">
                                        {{ is_array($val) ? json_encode($val) : $val }}
                                    </td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                @else
                    <p class="text-sm text-muted-soft italic">Tidak ada data dari BPJS.</p>
                @endif
            @else
                <p class="text-sm text-muted-soft italic">Memuat data...</p>
            @endif

            <div class="flex justify-end mt-4">
                <x-secondary-button wire:click="$dispatch('close-modal', { name: 'bpjs-status' })">
                    <x-ikon nama="batal" />
                    Tutup
                </x-secondary-button>
            </div>
        </div>
    </x-modal>

</div>

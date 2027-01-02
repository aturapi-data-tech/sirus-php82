<?php
// resources/views/pages/transaksi/ugd/daftar-ugd/daftar-ugd-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Support\LogPerubahan;
use App\Support\NomorPelayanan;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\OracleLob;
use App\Http\Traits\BPJS\VclaimTrait; // FIX #1: import tetap ada untuk use trait
use App\Http\Traits\Txn\RujukanMasuk\RujukanMasukTrait;

new class extends Component {
    // CATATAN: VclaimTrait tidak di-use di sini untuk menghindari potensi method conflict
    // dengan trait lain (sendResponse, sendError, signature, dll bisa bentrok).
    // Gunakan VclaimTrait::method() static call langsung.
    use EmrUGDTrait, MasterPasienTrait, WithRenderVersioningTrait, RujukanMasukTrait;

    #[Locked] // klien tak bisa membalik mode untuk lolos cek Ubah
    public string $formMode = 'create';
    public bool $isFormLocked = false;
    // true hanya selama modal terbuka — guard @if isi modal. Tidak bisa pakai $rjNo
    // karena mode create belum punya nomor kunjungan.
    public bool $modalTerbuka = false;

    public ?string $rjNo = null;
    /**
     * MODEL FORM pendaftaran UGD — bukan dokumen EMR. Pola sama dengan daftar-rj-actions
     * (1af09b7b): saat `create` isinya template header, saat `edit` dulu diisi dokumen
     * UTUH padahal penyimpanan hanya menyalin balik $allowedFields.
     */
    public array $formDaftar = [];

    /**
     * Kunci yang boleh tinggal di model form = union dari: (a) $allowedFields saat simpan,
     * (b) kunci getDefaultUGDTemplate(), (c) kunci yang hanya DIBACA untuk tampilan.
     */
    private const KUNCI_FORM = [
        'regNo', 'regName', 'drId', 'drDesc', 'poliId', 'poliDesc', 'klaimId', 'klaimStatus',
        'kunjunganId', 'entryId', 'entryDesc', 'rjDate', 'rjNo', 'shift', 'noAntrian',
        'noBooking', 'slCodeFrom', 'passStatus', 'rjStatus', 'txnStatus', 'ermStatus',
        'cekLab', 'kunjunganInternalStatus', 'noReferensi', 'postInap', 'internal12',
        'internal12Desc', 'internal12Options', 'kontrol12', 'kontrol12Desc',
        'kontrol12Options', 'taskIdPelayanan', 'tambahPendaftaran', 'sep',
        'kddrbpjs', 'kdpolibpjs', 'poliPrice', 'rjAdmin', 'rsAdmin', 'statusLanjutan',
    ];
    public array $dataPasien = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal', 'pasien', 'dokter'];

    /* ---- Klaim ---- */
    public string $klaimId = 'UM';
    public array $klaimOptions = [['klaimId' => 'UM', 'klaimDesc' => 'UMUM'], ['klaimId' => 'JM', 'klaimDesc' => 'BPJS'], ['klaimId' => 'JR', 'klaimDesc' => 'JASA RAHARJA'], ['klaimId' => 'JML', 'klaimDesc' => 'Asuransi Lain'], ['klaimId' => 'KR', 'klaimDesc' => 'Kronis']];

    /* ---- Cara Masuk UGD ---- */
    public string $entryId = '5';
    public array $entryOptions = [];

    /* ---- Status Lanjutan ---- */
    public string $statusLanjutan = 'BS';

    /**
     * Janji rujukan masuk yang sedang dipakai mendaftarkan pasien ini.
     *
     * Kosong = pendaftaran biasa (pasien datang sendiri). Terisi hanya lewat
     * daftar tunggu "Rujukan Masuk Disetujui", dan baru berakibat apa-apa
     * SETELAH kunjungannya tersimpan: janjinya ditandai terpakai dan IHS-nya
     * ditulis balik ke master pasien.
     */
    public array $rujukanMasuk = [];

    /* ===============================
     | MOUNT
     =============================== */
    /** Snapshot reqSep seperti tersimpan di DB — pembanding "isi SEP berubah" sebelum Update SEP. */
    public array $reqSepTersimpan = [];

    public function mount(): void
    {
        $this->registerAreas(['modal', 'pasien', 'dokter']);
        $this->formDaftar = $this->getDefaultUGDTemplate();
        $this->reqSepTersimpan = [];

        $this->entryOptions = DB::table('rsmst_entryugds')
            ->select('entry_id', 'entry_desc', 'rujukan_status')
            ->orderBy('entry_id')
            ->get()
            ->map(
                fn($r) => [
                    'entryId' => (string) $r->entry_id,
                    'entryDesc' => $r->entry_desc,
                    'rujukanStatus' => $r->rujukan_status,
                ],
            )
            ->toArray();
    }

    /* ===============================
     | OPEN CREATE
     =============================== */
    /**
     * @param  array  $rujukanMasuk  bahan dari daftar tunggu rujukan masuk;
     *                               kosong untuk pendaftaran biasa.
     */
    #[On('daftar-ugd.create.open')]
    #[Authorize('ugd.daftar.tambah')]
    public function openCreate(array $rujukanMasuk = []): void
    {
        $this->resetForm();
        $this->formMode = 'create';
        $this->resetValidation();

        $this->formDaftar = $this->getDefaultUGDTemplate();
        $this->reqSepTersimpan = [];

        $now = Carbon::now();
        $this->formDaftar['rjDate'] = $now->format('d/m/Y H:i:s');
        $this->formDaftar['shift'] = $this->resolveShiftByTime($now->format('H:i:s'));

        // Sebelum entryId dipindah ke formDaftar: rujukan mengubah Cara Masuk.
        $this->terapkanRujukanMasuk($rujukanMasuk);

        $this->formDaftar['entryId'] = $this->entryId;
        $this->formDaftar['entryDesc'] = collect($this->entryOptions)->firstWhere('entryId', $this->entryId)['entryDesc'] ?? '';

        $this->modalTerbuka = true;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'ugd-actions');

        // Pasien rujukan yang IHS-nya sudah terpetakan tak perlu dicari lagi —
        // kursor langsung ke isian berikutnya yang memang masih kosong.
        $this->dispatch(($this->formDaftar['regNo'] ?? '') !== '' ? 'focus-cari-dokter-ugd' : 'focus-cari-pasien-ugd');
    }

    /**
     * Isi form dari janji rujukan masuk yang pasiennya baru tiba.
     *
     * Yang diisi hanya yang memang berasal dari rujukan: identitas pasien dan
     * Cara Masuk. Dokter, klaim, dan waktu tetap diisi petugas — RS perujuk
     * tidak menentukan siapa yang menangani di sini.
     *
     * Pasien yang IHS-nya belum terpetakan (mayoritas) sengaja dibiarkan
     * kosong, bukan ditebak dari nama: nama dari SATUSEHAT hampir selalu tidak
     * ada, dan menebak berarti mendaftarkan orang yang salah.
     */
    private function terapkanRujukanMasuk(array $rujukanMasuk): void
    {
        if ($rujukanMasuk === []) {
            return;
        }

        $this->rujukanMasuk = $rujukanMasuk;

        // Cara Masuk "rujukan" dibaca dari master lewat rujukan_status, bukan
        // dipatok angka: id-nya bisa berbeda antar environment.
        $caraMasukRujukan = collect($this->entryOptions)
            ->first(fn(array $pilihan): bool => strtoupper(trim((string) ($pilihan['rujukanStatus'] ?? ''))) === 'Y');

        if ($caraMasukRujukan) {
            $this->entryId = (string) $caraMasukRujukan['entryId'];
        }

        $regNo = trim((string) ($rujukanMasuk['regNo'] ?? ''));

        if ($regNo === '') {
            return;
        }

        $this->formDaftar['regNo'] = $regNo;
        $this->formDaftar['regName'] = (string) ($rujukanMasuk['regName'] ?? '');
        $this->dataPasien = $this->findDataMasterPasien($regNo);
        $this->incrementVersion('pasien');
    }

    /* ===============================
     | OPEN EDIT
     =============================== */
    #[On('daftar-ugd.edit.open')]
    #[Authorize('ugd.daftar.ubah')]
    public function openEdit(string $rjNo): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;
        $this->formMode = 'edit';
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        if ($this->checkUGDStatus($rjNo)) {
            $this->isFormLocked = true;
            $this->dispatch('toast', type: 'warning', message: 'Data UGD ini sudah selesai dan tidak bisa diubah.');
        }

        // Hanya kunci milik form yang ditahan — cabang EMR tidak ikut ke snapshot.
        $this->formDaftar = array_intersect_key($data, array_flip(self::KUNCI_FORM));
        $this->reqSepTersimpan = $data['sep']['reqSep'] ?? [];
        $this->dataPasien = $this->findDataMasterPasien($this->formDaftar['regNo'] ?? '');
        $this->syncFromDataDaftarUGD();

        $this->modalTerbuka = true;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'ugd-actions');
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'ugd-actions');
    }

    /* ===============================
     | SAVE
     |
     | Pola:
     |   1. Guard read-only
     |   2. setDataPrimer() + validateDataUGD()
     |   3. DB::transaction: lock (edit only) + insert/update + updateJsonData()
     |   4. SEP API DI LUAR transaksi, SETELAH row tersimpan — sukses insert
     |      langsung persistSepNode() supaya SEP tak pernah yatim
     |   5. afterSave() DI LUAR transaksi
     =============================== */
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'ugd.daftar.tambah' : 'ugd.daftar.ubah');

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        $this->setDataPrimer();
        $this->validateDataUGD();

        $rjNo = $this->formDaftar['rjNo'] ?? null;
        if (!$rjNo) {
            $this->dispatch('toast', type: 'error', message: 'Nomor RJ tidak valid.');
            return;
        }

        try {
            // ============================================================
            // 0. GUARD ANTI-DUPLIKAT (cek dini) — double submit / dua tab
            //    membuat pasien yang sama terdaftar 2x dengan kode booking
            //    beda sepersekian detik. Beda dari RJ (blok per dokter+hari):
            //    pasien UGD sah datang 2x sehari, jadi bloknya berbasis
            //    jendela waktu 30 menit. Cek otoritatif diulang di dalam
            //    Cache::lock sebelum insert (menutup race antar request).
            // ============================================================
            if ($this->formMode === 'create') {
                $rjNoDuplikat = $this->cekDuplikatPendaftaran();
                if ($rjNoDuplikat) {
                    $this->dispatch('toast', type: 'error', message: "Pasien sudah terdaftar di UGD dalam 30 menit terakhir (No. UGD {$rjNoDuplikat}). Pendaftaran ganda dibatalkan.", title: 'Pendaftaran Ganda', position: 'top-end', duration: 8000);
                    return;
                }
            }

            // ============================================================
            // 1. DB TRANSACTION — SENGAJA SEBELUM SEP (pola sama daftar-rj).
            //    Bila simpan gagal (duplikat/ORA-00001/lock timeout), SEP
            //    belum tercipta di BPJS → tidak ada SEP yatim.
            // ============================================================
            $message = '';

            if ($this->formMode === 'create') {
                // Global lock + retry: cegah rj_no kembar antar request (PK RSTXN_UGDHDRS)
                // dan toleransi race lintas-sistem (legacy Oracle Dev 6i bypass app-lock).
                $maxAttempts = 5;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    try {
                        Cache::lock('lock:ugd-rjno-seq', 15)->block(5, function () use (&$message, &$rjNo) {
                            DB::transaction(function () use (&$message, &$rjNo) {
                                // Guard otoritatif: request kembar yang lolos cek dini
                                // tertahan lock ini — yang kalah terdeteksi di sini.
                                $rjNoDuplikat = $this->cekDuplikatPendaftaran();
                                if ($rjNoDuplikat) {
                                    throw new \RuntimeException("Pasien sudah terdaftar di UGD dalam 30 menit terakhir (No. UGD {$rjNoDuplikat}). Pendaftaran ganda dibatalkan.");
                                }

                                $rjNo = (string) ((int) DB::table('rstxn_ugdhdrs')->max('rj_no') + 1);
                                $this->formDaftar['rjNo'] = $rjNo;
                                DB::table('rstxn_ugdhdrs')->insert($this->buildPayload($rjNo, 'create'));
                                $this->updateJsonData($rjNo);
                                $message = 'Data UGD berhasil disimpan.';
                            });
                        });
                        break;
                    } catch (QueryException $e) {
                        if (str_contains($e->getMessage(), 'ORA-00001') && $attempt < $maxAttempts) {
                            usleep(random_int(50_000, 200_000));
                            continue;
                        }
                        throw $e;
                    }
                }

                // Janji rujukan ditandai terpakai SESUDAH kunjungannya benar-benar
                // tersimpan, dan DI LUAR transaksi: pendaftaran ini sudah sah walau
                // penandaannya gagal, jadi kegagalan dilaporkan terpisah alih-alih
                // menggagalkan pendaftaran yang sebenarnya sudah benar.
                if ($this->rujukanMasuk !== []) {
                    $this->tautkanJanjiRujukan($rjNo);
                }
            } else {
                DB::transaction(function () use ($rjNo, &$message) {
                    $this->lockUGDRow($rjNo);
                    // Layar lain bisa lebih dulu mengisi nomor sejak form ini dibaca — pakai yang tersimpan.
                    $this->formDaftar['noBooking'] = NomorPelayanan::ambilNomorYangSudahAda(NomorPelayanan::LAYANAN_UGD, $rjNo) ?? $this->formDaftar['noBooking'];
                    DB::table('rstxn_ugdhdrs')->where('rj_no', $rjNo)->update($this->buildPayload($rjNo, 'update'));
                    $this->updateJsonData($rjNo);
                    $message = 'Data UGD berhasil diperbarui.';
                });
            }

            // ============================================================
            // 2. SEP API — di luar transaksi, SETELAH row tersimpan; sukses
            //    insert langsung di-persist (persistSepNode) sehingga SEP
            //    tidak pernah yatim walau ada kegagalan lain setelahnya.
            // ============================================================
            $isBpjs = ($this->formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($this->formDaftar['klaimId'] ?? '') === 'JM';

            if ($isBpjs) {
                $this->handleSepCreation();
            }

            // ============================================================
            // 3. AFTER SAVE — di luar transaksi
            // ============================================================
            $this->afterSave($message);
        } catch (LockTimeoutException) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sedang sibuk, silakan coba lagi.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (QueryException $e) {
            $this->handleDatabaseError($e);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BUILD PAYLOAD
     =============================== */
    private function buildPayload(int|string $rjNo, string $mode): array
    {
        $base = [
            'rj_no' => $rjNo,
            'rj_date' => DB::raw("to_date('{$this->formDaftar['rjDate']}','dd/mm/yyyy hh24:mi:ss')"),
            'reg_no' => $this->formDaftar['regNo'],
            'nobooking' => $this->formDaftar['noBooking'],
            'no_antrian' => $this->formDaftar['noAntrian'] ?? 1,
            'klaim_id' => $this->formDaftar['klaimId'],
            'entry_id' => $this->formDaftar['entryId'],
            'poli_id' => null,
            'dr_id' => $this->formDaftar['drId'],
            'shift' => $this->formDaftar['shift'] ?? 3,
            'txn_status' => $this->formDaftar['txnStatus'] ?? 'A',
            'rj_status' => $this->formDaftar['rjStatus'] ?? 'A',
            'erm_status' => $this->formDaftar['ermStatus'] ?? 'A',
            'pass_status' => ($this->formDaftar['passStatus'] ?? 'O') === 'N' ? 'N' : 'O',
            'cek_lab' => $this->formDaftar['cekLab'] ?? 0,
            'sl_codefrom' => $this->formDaftar['slCodeFrom'] ?? '02',
            'kunjungan_internal_status' => $this->formDaftar['kunjunganInternalStatus'] ?? 0,
            'push_antrian_bpjs_status' => null,
            'push_antrian_bpjs_json' => null,
            'waktu_masuk_pelayanan' => DB::raw("to_date('{$this->formDaftar['rjDate']}','dd/mm/yyyy hh24:mi:ss')"),
            'vno_sep' => $this->formDaftar['sep']['noSep'] ?? '',
        ];

        if ($mode === 'create') {
            $base['status_lanjutan'] = 'BS';
            $base['death_on_igd_status'] = 'N';
            $base['before_after'] = 'B';
            $base['out_desc'] = 'RAWAT';

            // Mode CREATE: include admin prices dari JSON (sudah di-set oleh
            // recomputeAdminPrices() saat user pilih dokter / ubah klaim).
            // Safety: re-compute kalau JSON belum punya.
            if (!isset($this->formDaftar['rsAdmin'])) {
                $this->recomputeAdminPrices();
            }
            $base['rs_admin']   = (int) ($this->formDaftar['rsAdmin'] ?? 0);
            $base['rj_admin']   = (int) ($this->formDaftar['rjAdmin'] ?? 0);
            $base['poli_price'] = (int) ($this->formDaftar['poliPrice'] ?? 0);
        }

        return $base;
    }

    /**
     * Hitung & sync admin prices ke JSON ($this->formDaftar) berdasarkan
     * state current (drId, klaimId, klaimStatus, passStatus). Tidak menulis ke DB.
     *
     * Dipanggil saat user pilih dokter (ugdFormDokter) dan saat klaimId berubah
     * via updated() hook. Saat save (mode create), buildPayload() ambil nilai ini.
     */
    private function recomputeAdminPrices(): void
    {
        $klaimId    = $this->formDaftar['klaimId'] ?? 'UM';
        $passStatus = $this->formDaftar['passStatus'] ?? 'O';
        $drId       = $this->formDaftar['drId'] ?? '';

        // Kronis ATAU dokter belum dipilih → 0 semua
        if ($klaimId === 'KR' || empty($drId)) {
            $this->formDaftar['rsAdmin']   = 0;
            $this->formDaftar['rjAdmin']   = 0;
            $this->formDaftar['poliPrice'] = 0;
            return;
        }

        $dokter = DB::table('rsmst_doctors')
            ->select('rs_admin', 'ugd_price', 'ugd_price_bpjs')
            ->where('dr_id', $drId)
            ->first();

        $klaimStatus = $this->formDaftar['klaimStatus']
            ?? (DB::table('rsmst_klaimtypes')->where('klaim_id', $klaimId)->value('klaim_status') ?? 'UMUM');

        $this->formDaftar['rsAdmin'] = (int) ($dokter->rs_admin ?? 0);

        // pass_status 'N' = boleh charge admin OB; selain N → 0
        $this->formDaftar['rjAdmin'] = $passStatus === 'N'
            ? (int) (DB::table('rsmst_parameters')->where('par_id', 1)->value('par_value') ?? 0)
            : 0;

        $this->formDaftar['poliPrice'] = (int) ($klaimStatus === 'BPJS'
            ? ($dokter->ugd_price_bpjs ?? 0)
            : ($dokter->ugd_price ?? 0));
    }

    /**
     * Cek pasien sudah punya pendaftaran UGD aktif (rj_status bukan 'F' batal) dengan
     * rj_date berselisih < 30 menit dari kunjungan yang akan disimpan. Return
     * rj_no existing bila ada, null bila aman. Dipanggil 2x saat create: cek dini
     * (sebelum SEP BPJS) dan cek otoritatif di dalam Cache::lock sebelum insert.
     * Jendela 30 menit (bukan blok per-hari seperti RJ) karena pasien UGD sah
     * datang lebih dari sekali dalam sehari.
     */
    private function cekDuplikatPendaftaran(): ?string
    {
        $regNo  = $this->formDaftar['regNo'] ?? '';
        $rjDate = $this->formDaftar['rjDate'] ?? '';

        if (empty($regNo) || empty($rjDate)) return null;

        $rjNoExisting = DB::table('rstxn_ugdhdrs')
            ->where('reg_no', $regNo)
            ->whereRaw("NVL(rj_status,'A') != 'F'")
            ->whereRaw("ABS(rj_date - to_date(?,'dd/mm/yyyy hh24:mi:ss')) * 1440 < 30", [$rjDate])
            ->value('rj_no');

        return $rjNoExisting ? (string) $rjNoExisting : null;
    }

    /* ===============================
     | SET DATA PRIMER
     =============================== */
    private function setDataPrimer(): void
    {
        $data = &$this->formDaftar;

        $data['entryId'] = $this->entryId;
        $data['entryDesc'] = collect($this->entryOptions)->firstWhere('entryId', $this->entryId)['entryDesc'] ?? '';

        // Nomor yang sudah keluar dipakai terus: saat edit acuannya tabel, bukan isi form.
        // Nomor baru hanya dibuat kalau memang belum ada.
        $nomorPelayanan = null;
        if ($this->formMode === 'edit') {
            $nomorPelayanan = NomorPelayanan::ambilNomorYangSudahAda(NomorPelayanan::LAYANAN_UGD, $data['rjNo'] ?? null);
        } elseif (NomorPelayanan::nomorFormBolehDipakai(NomorPelayanan::LAYANAN_UGD, $data['noBooking'] ?? null)) {
            $nomorPelayanan = $data['noBooking'];
        }
        $data['noBooking'] = $nomorPelayanan ?? NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_UGD);

        if (empty($data['rjNo'])) {
            // Placeholder agar lolos validateDataUGD() — rj_no asli di-generate ulang
            // di dalam Cache::lock('lock:ugd-rjno-seq') + DB::transaction saat insert.
            $maxRjNo = DB::table('rstxn_ugdhdrs')->max('rj_no');
            $data['rjNo'] = $maxRjNo ? $maxRjNo + 1 : 1;
        }

        if (empty($data['noAntrian'])) {
            if (!empty($data['klaimId']) && $data['klaimId'] !== 'KR') {
                $tglAntrian = Carbon::createFromFormat('d/m/Y H:i:s', $data['rjDate'])->format('dmY');
                $count = DB::table('rstxn_ugdhdrs')
                    ->where('dr_id', $data['drId'])
                    ->where('klaim_id', '!=', 'KR')
                    ->whereRaw("to_char(rj_date,'ddmmyyyy') = ?", [$tglAntrian])
                    ->count();
                $data['noAntrian'] = $count + 1;
            } else {
                $data['noAntrian'] = 999;
            }
        }

        $data['taskIdPelayanan'] ??= [];

        // Jejak rujukan di JSON kunjungan. Inilah node yang dibaca pengirim
        // Encounter untuk mengisi basedOn — serviceRequestId sengaja kosong:
        // rujukan resminya baru diterbitkan perujuk SESUDAH kita setuju, jadi
        // nomornya dipungut belakangan, bukan saat pendaftaran.
        if ($this->rujukanMasuk !== []) {
            $data['rujukanMasuk'] = [
                'rujukanMasukNo' => (int) ($this->rujukanMasuk['rujukanMasukNo'] ?? 0),
                'taskId' => (string) ($this->rujukanMasuk['taskId'] ?? ''),
                'rencanaId' => (string) ($this->rujukanMasuk['rencanaId'] ?? ''),
                'noPermintaan' => (string) ($this->rujukanMasuk['noPermintaan'] ?? ''),
                'perujukOrgId' => (string) ($this->rujukanMasuk['perujukOrgId'] ?? ''),
                'perujukNama' => (string) ($this->rujukanMasuk['perujukNama'] ?? ''),
                'pasienIhs' => (string) ($this->rujukanMasuk['pasienIhs'] ?? ''),
                'serviceRequestId' => '',
            ];
        }
    }

    protected function rules(): array
    {
        return [
            'formDaftar.regNo' => 'bail|required|exists:rsmst_pasiens,reg_no',
            'formDaftar.drId' => 'required|exists:rsmst_doctors,dr_id',
            'formDaftar.drDesc' => 'required|string',
            'formDaftar.rjDate' => 'required|date_format:d/m/Y H:i:s',
            'formDaftar.rjNo' => 'required|numeric',
            'formDaftar.shift' => 'required|in:1,2,3',
            'formDaftar.noAntrian' => 'required|numeric|min:1|max:999',
            'formDaftar.noBooking' => 'required|string',
            'formDaftar.slCodeFrom' => 'required|in:01,02',
            'formDaftar.rjStatus' => 'required|in:A,L,I',
            'formDaftar.txnStatus' => 'required|in:A,L,H',
            'formDaftar.ermStatus' => 'required|in:A,L',
            'formDaftar.cekLab' => 'required|in:0,1',
            'formDaftar.kunjunganInternalStatus' => 'required|in:0,1',
            'formDaftar.klaimId' => 'required|exists:rsmst_klaimtypes,klaim_id',
            'formDaftar.noReferensi' => 'nullable|string|min:3|max:19',
        ];
    }

    protected function messages(): array
    {
        return [
            'formDaftar.noReferensi.min' => ':attribute minimal :min karakter.',
            'formDaftar.noReferensi.max' => ':attribute maksimal :max karakter.',
            'formDaftar.regNo.required' => ':attribute wajib diisi.',
            'formDaftar.regNo.exists' => ':attribute tidak ditemukan.',
            'formDaftar.drId.required' => ':attribute wajib diisi.',
            'formDaftar.drId.exists' => ':attribute tidak ditemukan.',
            'formDaftar.drDesc.required' => ':attribute wajib diisi.',
            'formDaftar.rjDate.required' => ':attribute wajib diisi.',
            'formDaftar.rjDate.date_format' => 'Format :attribute harus dd/mm/yyyy hh:mm:ss.',
            'formDaftar.rjNo.required' => ':attribute wajib diisi.',
            'formDaftar.rjNo.numeric' => ':attribute harus berupa angka.',
            'formDaftar.shift.required' => ':attribute wajib diisi.',
            'formDaftar.shift.in' => ':attribute tidak valid.',
            'formDaftar.noAntrian.required' => ':attribute wajib diisi.',
            'formDaftar.noAntrian.numeric' => ':attribute harus berupa angka.',
            'formDaftar.noAntrian.min' => ':attribute minimal :min.',
            'formDaftar.noAntrian.max' => ':attribute maksimal :max.',
            'formDaftar.noBooking.required' => ':attribute wajib diisi.',
            'formDaftar.slCodeFrom.required' => ':attribute wajib diisi.',
            'formDaftar.slCodeFrom.in' => ':attribute tidak valid.',
            'formDaftar.rjStatus.required' => ':attribute wajib diisi.',
            'formDaftar.rjStatus.in' => ':attribute tidak valid.',
            'formDaftar.txnStatus.required' => ':attribute wajib diisi.',
            'formDaftar.txnStatus.in' => ':attribute tidak valid.',
            'formDaftar.ermStatus.required' => ':attribute wajib diisi.',
            'formDaftar.ermStatus.in' => ':attribute tidak valid.',
            'formDaftar.cekLab.required' => ':attribute wajib diisi.',
            'formDaftar.cekLab.in' => ':attribute tidak valid.',
            'formDaftar.kunjunganInternalStatus.required' => ':attribute wajib diisi.',
            'formDaftar.kunjunganInternalStatus.in' => ':attribute tidak valid.',
            'formDaftar.klaimId.required' => ':attribute wajib diisi.',
            'formDaftar.klaimId.exists' => ':attribute tidak ditemukan.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formDaftar.regNo' => 'Pasien',
            'formDaftar.drId' => 'Dokter',
            'formDaftar.drDesc' => 'Dokter',
            'formDaftar.rjDate' => 'Tanggal masuk',
            'formDaftar.rjNo' => 'Nomor kunjungan',
            'formDaftar.shift' => 'Shift',
            'formDaftar.noAntrian' => 'Nomor antrean',
            'formDaftar.noBooking' => 'Kode booking',
            'formDaftar.slCodeFrom' => 'Asal pasien',
            'formDaftar.rjStatus' => 'Status kunjungan',
            'formDaftar.txnStatus' => 'Status transaksi',
            'formDaftar.ermStatus' => 'Status rekam medis',
            'formDaftar.cekLab' => 'Status laboratorium',
            'formDaftar.kunjunganInternalStatus' => 'Status kunjungan internal',
            'formDaftar.klaimId' => 'Jenis klaim',
            'formDaftar.noReferensi' => 'Nomor referensi',
        ];
    }

    /* ===============================
     | VALIDATE DATA UGD
     |
     | ⚠️  UGD: noReferensi TIDAK required meski BPJS
     =============================== */
    private function validateDataUGD(): void
    {
        $this->validate();
    }

    /* ===============================
     | UPDATE JSON DATA
     =============================== */
    /**
     * Field yang perubahannya layak muncul di Log Aktivitas, beserta labelnya.
     * Subset dari $allowedFields — field teknis sengaja tidak diikutkan.
     */
    private const LABEL_LOG_UGD = [
        'drDesc'      => 'Dokter',
        'klaimId'     => 'Klaim',
        'entryDesc'   => 'Cara Masuk',
        'rjDate'      => 'Waktu kunjungan',
        'shift'       => 'Shift',
        'noAntrian'   => 'No. Antrian',
        'noReferensi' => 'No. Referensi',
    ];

    private function updateJsonData(int|string $rjNo): void
    {
        $allowedFields = ['regNo', 'drId', 'drDesc', 'klaimId', 'klaimStatus', 'entryId', 'entryDesc', 'rjDate', 'shift', 'noAntrian', 'noBooking', 'slCodeFrom', 'passStatus', 'rjStatus', 'txnStatus', 'ermStatus', 'cekLab', 'kunjunganInternalStatus', 'noReferensi', 'taskIdPelayanan', 'sep'];

        if ($this->formMode === 'create') {
            $this->updateJsonUGD((int) $rjNo, $this->formDaftar);

            $asalRujukan = '';
            if ($this->rujukanMasuk !== []) {
                $asalRujukan = ' - dari rujukan masuk '
                    . (($this->rujukanMasuk['noPermintaan'] ?? '') ?: ($this->rujukanMasuk['taskId'] ?? '-'))
                    . ' RS ' . (($this->rujukanMasuk['perujukNama'] ?? '') ?: ($this->rujukanMasuk['perujukOrgId'] ?? '-'));
            }

            $this->appendAdminLogUGD((int) $rjNo, 'Pendaftaran UGD - '
                . ($this->formDaftar['drDesc'] ?? '-') . ', klaim '
                . ($this->formDaftar['klaimId'] ?? '-') . ', cara masuk '
                . ($this->formDaftar['entryDesc'] ?? '-') . $asalRujukan);

            return;
        }

        // GUARD anti data-loss: kalau kolom JSON ADA tapi gagal di-decode
        // (CLOB rusak/terpotong), findDataUGD fallback ke template kosong (tanpa
        // EMR/TTV) — kalau diteruskan, data EMR tertimpa hilang. Maka batalkan.
        $rawJson = OracleLob::read(
            DB::table('rstxn_ugdhdrs')->where('rj_no', $rjNo)->value('datadaftarugd_json'),
            'rstxn_ugdhdrs', 'rj_no', $rjNo, 'datadaftarugd_json',
        );
        if (trim($rawJson) !== '') {
            $decoded = json_decode($rawJson, true);
            $rawValid = is_array($decoded) && isset($decoded['rjNo']) && (int) $decoded['rjNo'] === (int) $rjNo;
            if (! $rawValid) {
                throw new \RuntimeException('Data UGD existing gagal dibaca (JSON rusak/terpotong). Simpan dibatalkan agar data EMR (TTV, dll.) tidak hilang — muat ulang halaman lalu coba lagi.');
            }
        }

        $existing = $this->findDataUGD($rjNo);

        if (empty($existing)) {
            throw new \RuntimeException('Data UGD tidak ditemukan saat update JSON, simpan dibatalkan.');
        }

        // Potret sebelum digabung — dasar pembanding untuk log perubahan.
        $sebelum = $existing;

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $this->formDaftar)) {
                $existing[$field] = $this->formDaftar[$field];
            }
        }

        $this->updateJsonUGD((int) $rjNo, $existing);

        $ringkasan = LogPerubahan::ringkas($sebelum, $existing, self::LABEL_LOG_UGD);
        if ($ringkasan !== '') {
            $this->appendAdminLogUGD((int) $rjNo, 'Ubah pendaftaran UGD - ' . $ringkasan);
        }
    }

    /* ===============================
     | AFTER SAVE
     =============================== */
    private function afterSave(string $message): void
    {
        // Jika create → switch ke edit mode, tetap di modal
        if ($this->formMode === 'create') {
            $this->formMode = 'edit';
            $this->rjNo = $this->formDaftar['rjNo'];
        }

        $this->syncFromDataDaftarUGD();

        $noSep = $this->formDaftar['sep']['noSep'] ?? '';
        $sepInfo = $noSep ? " | SEP: {$noSep}" : '';

        $this->dispatch('toast', type: 'success', message: $message . $sepInfo);
        $this->dispatch('refresh-after-ugd.saved');
    }

    /* ===============================
     | TAUTKAN JANJI RUJUKAN MASUK
     =============================== */
    /**
     * Tutup lingkaran janji rujukan → kunjungan nyata.
     *
     * Dua tulisan, dua akibat berbeda kalau gagal, jadi keduanya diperingatkan
     * apa adanya dan tak satu pun boleh menjatuhkan pendaftaran yang sudah
     * tersimpan:
     *
     *   1. Menandai janji terpakai — gagal berarti pasiennya tetap tampil di
     *      daftar tunggu; petugas berikutnya bisa mendaftarkannya dua kali.
     *   2. Menulis balik IHS ke master pasien — inilah yang membuat cakupan
     *      PATIENT_UUID (per 26/08 baru 4,7%) menambal sendiri, sehingga rujukan
     *      berikutnya untuk pasien ini langsung ketemu tanpa dicari manual.
     */
    private function tautkanJanjiRujukan(int|string $rjNo): void
    {
        $nomorJanji = (int) ($this->rujukanMasuk['rujukanMasukNo'] ?? 0);
        $regNo = (string) ($this->formDaftar['regNo'] ?? '');

        if ($nomorJanji <= 0 || $regNo === '') {
            return;
        }

        $penandaan = $this->tandaiRujukanMasukDidaftarkan($nomorJanji, [
            'regNo' => $regNo,
            'jenis' => 'ugd',
            'noKunjungan' => (int) $rjNo,
        ]);

        if ($penandaan['sudahAda']) {
            // Petugas lain menang balapan: janji yang sama sudah dipakai
            // kunjungan lain. Kunjungan yang baru saja dibuat TIDAK dihapus —
            // menghapus kunjungan orang lain lebih berbahaya daripada dobel yang
            // terlihat — tapi harus disebut supaya salah satunya dibatalkan.
            $this->dispatch('toast', type: 'warning', message: 'Janji rujukan ini sudah dipakai kunjungan No. UGD ' . ($penandaan['noKunjungan'] ?? '-') . '. Pendaftaran barusan kemungkinan dobel — periksa dan batalkan salah satunya.', duration: 10000);
        } elseif (! $penandaan['tersimpan']) {
            $this->dispatch('toast', type: 'warning', message: 'Pendaftaran tersimpan, tapi janji rujukannya gagal ditandai: ' . $penandaan['pesan'] . ' Pasien masih akan tampil di daftar Rujukan Masuk.', duration: 10000);
        }

        $ihs = trim((string) ($this->rujukanMasuk['pasienIhs'] ?? ''));

        if ($ihs === '') {
            return;
        }

        $pemetaan = $this->simpanPatientUuidPasien($regNo, $ihs);

        if ($pemetaan['bentrok']) {
            $this->dispatch('toast', type: 'warning', message: 'IHS rujukan tidak dipetakan: ' . $pemetaan['pesan'] . ' Pastikan pasien yang dipilih memang pasien yang dirujuk.', duration: 10000);
        }
    }

    /* ===============================
     | DB ERROR HANDLER
     =============================== */
    private function handleDatabaseError(QueryException $e): void
    {
        $code = $e->errorInfo[1] ?? 0;
        $map = [
            1 => 'Duplikasi data, record sudah ada.',
            1400 => 'Field wajib tidak boleh kosong.',
            2291 => 'Data referensi tidak valid.',
            2292 => 'Data sedang digunakan.',
        ];
        $this->dispatch('toast', type: 'error', message: $map[$code] ?? 'Kesalahan database: ' . $e->getMessage());
    }

    /* ===============================
     | SEP HANDLERS — di luar transaksi
     =============================== */
    private function handleSepCreation(): void
    {
        $sudahAdaSEP = !empty($this->formDaftar['sep']['noSep']);
        $hasReqSep = !empty($this->formDaftar['sep']['reqSep']);

        if (!$sudahAdaSEP && $hasReqSep) {
            $this->pushInsertSEP($this->formDaftar['sep']['reqSep']);
        } elseif ($sudahAdaSEP && $hasReqSep && $this->reqSepBerubah()) {
            $this->pushUpdateSEP($this->formDaftar['sep']['reqSep']);
        }
    }

    /**
     * Update SEP hanya bila isi reqSep beda dari yang tersimpan di DB. Simpan ulang
     * pendaftaran tanpa menyentuh SEP dulu selalu mengirim ulang isi yang sama ke BPJS.
     */
    private function reqSepBerubah(): bool
    {
        return ($this->formDaftar['sep']['reqSep'] ?? []) != $this->reqSepTersimpan;
    }

    private function pushInsertSEP(array $reqSep): void
    {
        if (empty($reqSep)) {
            return;
        }
        try {
            // Static call — VclaimTrait tidak di-use di class ini (potensi method conflict)
            $response = VclaimTrait::sep_insert($reqSep)->getOriginalContent();
            $code = $response['metadata']['code'] ?? 500;

            if ($code == 200) {
                $sepData = $response['response']['sep'] ?? null;
                if ($sepData) {
                    $this->formDaftar['sep']['noSep'] = $sepData['noSep'] ?? '';
                    $this->formDaftar['sep']['resSep'] = $sepData;
                    $this->reqSepTersimpan = $reqSep;

                    // Persist SEGERA — SEP di BPJS sudah tercipta, tidak boleh yatim.
                    $this->persistSepNode();

                    $this->dispatch('toast', type: 'success', message: "SEP berhasil dibuat: {$sepData['noSep']}");
                }
            } else {
                $msg = $response['metadata']['message'] ?? 'Gagal membuat SEP';
                $this->dispatch('toast', type: 'error', message: "SEP gagal ({$code}): {$msg}");
            }
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Error SEP: ' . $e->getMessage());
        }
    }

    /**
     * Tulis node sep + kolom vno_sep dalam transaksi kecil TERPISAH dari alur
     * simpan utama (pola sama persistSepNode daftar-rj). Baca fresh dari DB
     * lalu timpa hanya key sep — jangan replace penuh.
     */
    private function persistSepNode(string $konteks = 'tercipta'): void
    {
        $rjNo = $this->formDaftar['rjNo'] ?? null;
        if (empty($rjNo)) {
            $this->dispatch('toast', type: 'warning', message: 'SEP ' . $konteks . ' tapi No. UGD belum ada — noSep: ' . ($this->formDaftar['sep']['noSep'] ?? '-') . '. Simpan ulang pendaftaran.');
            return;
        }

        try {
            DB::transaction(function () use ($rjNo) {
                $this->lockUGDRow($rjNo);

                $fresh = $this->findDataUGD($rjNo) ?: $this->formDaftar;
                $fresh['sep'] = $this->formDaftar['sep'] ?? [];
                $this->updateJsonUGD((int) $rjNo, $fresh);

                DB::table('rstxn_ugdhdrs')
                    ->where('rj_no', $rjNo)
                    ->update(['vno_sep' => $this->formDaftar['sep']['noSep'] ?? '']);
            });
        } catch (\Throwable $e) {
            // SEP sudah ada di BPJS — beri tahu noSep-nya supaya bisa dicatat manual.
            $this->dispatch('toast', type: 'error', message: 'SEP ' . ($this->formDaftar['sep']['noSep'] ?? '-') . ' ' . $konteks . ' di BPJS tapi GAGAL tercatat lokal: ' . $e->getMessage() . ' — ulangi Simpan tanpa menutup form.', duration: 10000);
        }
    }

    private function pushUpdateSEP(array $reqSep): void
    {
        if (empty($reqSep) || empty($this->formDaftar['sep']['noSep'])) {
            return;
        }
        try {
            $noSep = $this->formDaftar['sep']['noSep'];
            $t = $reqSep['request']['t_sep'] ?? [];

            $payload = [
                'request' => [
                    't_sep' => [
                        'noSep' => $noSep,
                        'klsRawat' => $t['klsRawat'] ?? [],
                        'noMR' => $t['noMR'] ?? '',
                        'catatan' => $t['catatan'] ?? '',
                        'diagAwal' => $t['diagAwal'] ?? '',
                        'poli' => ['tujuan' => $t['poli']['tujuan'] ?? 'IGD', 'eksekutif' => '0'],
                        'cob' => ['cob' => '0'],
                        'katarak' => ['katarak' => '0'],
                        'jaminan' => $t['jaminan'] ?? ['lakaLantas' => '0'],
                        'dpjpLayan' => $t['dpjpLayan'] ?? '',
                        'noTelp' => $t['noTelp'] ?? '',
                        'user' => 'siRUS',
                    ],
                ],
            ];

            // Static call — VclaimTrait tidak di-use di class ini (potensi method conflict)
            $response = VclaimTrait::sep_update($payload)->getOriginalContent();
            $code = $response['metadata']['code'] ?? 500;
            $msg = $response['metadata']['message'] ?? '';
            if ($code == 200) {
                $this->reqSepTersimpan = $reqSep;
                $this->dispatch('toast', type: 'success', message: "Update SEP ({$code}): {$msg}");
            } else {
                $this->batalkanPerubahanSep("Update SEP ditolak BPJS ({$code}): {$msg}");
            }
        } catch (\Exception $e) {
            $this->batalkanPerubahanSep('Update SEP gagal: ' . $e->getMessage());
        }
    }

    /**
     * BPJS menolak / tidak terjangkau saat Update SEP: JSON kita sudah memuat reqSep
     * baru, sedangkan BPJS masih memegang isi lama. Supaya keduanya tidak berbeda,
     * reqSep dikembalikan ke salinan yang tercatat di BPJS lalu ditulis ulang ke DB.
     */
    private function batalkanPerubahanSep(string $alasan): void
    {
        if (empty($this->reqSepTersimpan)) {
            $this->dispatch('toast', type: 'error', message: $alasan);
            return;
        }

        $this->formDaftar['sep']['reqSep'] = $this->reqSepTersimpan;
        $this->persistSepNode('ditolak perubahannya');
        $this->incrementVersion('modal');
        $this->dispatch('toast', type: 'warning', message: $alasan . ' — perubahan SEP dibatalkan, isi lokal dikembalikan sesuai yang tercatat di BPJS.', duration: 10000);
    }

    /* ===============================
     | LOV LISTENERS
     =============================== */
    #[On('lov.selected.ugdFormPasien')]
    public function ugdFormPasien(string $target, array $payload): void
    {
        $this->formDaftar['regNo'] = $payload['reg_no'] ?? '';
        $this->formDaftar['regName'] = $payload['reg_name'] ?? '';
        // Panel rujukan tak boleh lagi menyebut pasiennya "dikenali dari IHS".
        if ($this->rujukanMasuk !== []) {
            $this->rujukanMasuk['pasienDipilihPetugas'] = true;
        }
        $this->dataPasien = $this->findDataMasterPasien($this->formDaftar['regNo']);
        $this->incrementVersion('pasien');
        $this->incrementVersion('modal');
        $this->dispatch('focus-cari-dokter-ugd');
    }

    #[On('lov.selected.ugdFormDokter')]
    public function ugdFormDokter(string $target, array $payload): void
    {
        $this->formDaftar['drId'] = $payload['dr_id'] ?? '';
        $this->formDaftar['drDesc'] = $payload['dr_name'] ?? '';
        $this->formDaftar['kddrbpjs'] = $payload['kd_dr_bpjs'] ?? '';
        $this->formDaftar['kdpolibpjs'] = $payload['kd_poli_bpjs'] ?? '';

        // Auto-set tarif admin dari master dokter (rs_admin, ugd_price/ugd_price_bpjs)
        $this->recomputeAdminPrices();

        $this->incrementVersion('dokter');
        $this->incrementVersion('modal');
    }

    /**
     * SEP dihapus di BPJS dari modal VClaim: kosongkan node sep (termasuk reqSep,
     * supaya simpan berikutnya tidak menerbitkan SEP baru diam-diam) + vno_sep.
     */
    #[On('sep-deleted-ugd')]
    public function handleSepDeleted(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'ugd.daftar.tambah' : 'ugd.daftar.ubah');

        $this->formDaftar['sep'] = ['noSep' => '', 'reqSep' => [], 'resSep' => []];
        $this->reqSepTersimpan = [];
        $this->persistSepNode('terhapus');
        $this->incrementVersion('modal');
    }

    #[On('sep-generated-ugd')]
    public function handleSepGenerated(array $reqSep): void
    {
        Gate::authorize($this->formMode === 'create' ? 'ugd.daftar.tambah' : 'ugd.daftar.ubah');

        $this->formDaftar['sep']['reqSep'] = $reqSep;

        $noRujukan = $reqSep['request']['t_sep']['rujukan']['noRujukan'] ?? null;
        if ($noRujukan) {
            $this->formDaftar['noReferensi'] = $noRujukan;
        }

        $this->incrementVersion('modal');
    }

    /* ===============================
     | VCLAIM
     =============================== */
    public function openVclaimModal(): void
    {
        if (empty($this->formDaftar['regNo'])) {
            $this->dispatch('toast', type: 'error', message: 'Pilih pasien terlebih dahulu.');
            return;
        }

        $isBpjs = ($this->formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($this->formDaftar['klaimId'] ?? '') === 'JM';

        if (!$isBpjs) {
            $this->dispatch('toast', type: 'error', message: 'Fitur SEP hanya untuk pasien BPJS.');
            return;
        }

        $this->dispatch('open-vclaim-modal-ugd', rjNo: $this->rjNo, regNo: $this->formDaftar['regNo'], drId: $this->formDaftar['drId'], drDesc: $this->formDaftar['drDesc'], poliId: 'UGD', poliDesc: 'Instalasi Gawat Darurat', kdpolibpjs: $this->formDaftar['kdpolibpjs'] ?? null, noReferensi: $this->formDaftar['noReferensi'] ?? null, sepData: $this->formDaftar['sep'] ?? []);
    }

    public function cetakSEP(): void
    {
        if (empty($this->formDaftar['sep']['noSep'])) {
            $this->dispatch('toast', type: 'error', message: 'Tidak ada SEP untuk dicetak.');
            return;
        }
        $this->dispatch('cetak-sep-ugd.open', rjNo: $this->rjNo);
    }

    /* ===============================
     | UPDATED HOOKS
     =============================== */
    public function updated(string $name, mixed $value): void
    {
        if ($name === 'klaimId') {
            $this->klaimId = $value;
            $this->formDaftar['klaimId'] = $value;
            $this->formDaftar['klaimStatus'] = DB::table('rsmst_klaimtypes')->where('klaim_id', $value)->value('klaim_status') ?? 'UMUM';

            // Re-hitung tarif admin: Kronis → 0, BPJS pakai ugd_price_bpjs, dst.
            $this->recomputeAdminPrices();

            $this->incrementVersion('modal');
        }

        if ($name === 'formDaftar.rjDate' && !empty($value)) {
            try {
                $time = Carbon::createFromFormat('d/m/Y H:i:s', $value)->format('H:i:s');
                $this->formDaftar['shift'] = $this->resolveShiftByTime($time);
            } catch (\Throwable $e) {
                // Format belum valid (user masih mengetik) — biarkan shift apa adanya
            }
        }
    }

    public function shiftMismatchMessage(): ?string
    {
        $rjDate = $this->formDaftar['rjDate'] ?? '';
        $shift = (string) ($this->formDaftar['shift'] ?? '');
        if (empty($rjDate) || empty($shift)) return null;

        try {
            $time = Carbon::createFromFormat('d/m/Y H:i:s', $rjDate)->format('H:i:s');
        } catch (\Throwable $e) {
            return null;
        }

        $expected = $this->resolveShiftByTime($time);
        if ($expected === $shift) return null;

        return "Jam {$time} seharusnya Shift {$expected}, bukan Shift {$shift}.";
    }

    private function resolveShiftByTime(string $time): string
    {
        // Oracle treats '' as NULL, jadi whereNotNull sudah cukup — jangan tambah where('!=',''),
        // karena `col != NULL` selalu unknown/false → semua row ter-filter habis.
        $row = DB::table('rstxn_shiftctls')
            ->select('shift')
            ->whereNotNull('shift_start')
            ->whereNotNull('shift_end')
            ->whereRaw('? BETWEEN shift_start AND shift_end', [$time])
            ->first();

        return (string) ($row?->shift ?? '1');
    }

    /* ===============================
     | iDRG (E-Klaim Kemenkes)
     =============================== */
    // Modal iDRG/INACBG full pindah ke SFC idrg-ugd-actions (sibling component
    // di-embed di ⚡daftar-ugd.blade.php). Trigger lewat dispatch event
    // 'daftar-ugd.idrg.open'.

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->reset(['rjNo', 'formDaftar', 'dataPasien', 'rujukanMasuk']);
        $this->resetVersion();
        $this->modalTerbuka = false;
        $this->klaimId = 'UM';
        $this->entryId = '5';
        $this->statusLanjutan = 'BS';
        $this->formMode = 'create';
        $this->isFormLocked = false;
    }

    private function syncFromDataDaftarUGD(): void
    {
        $this->klaimId = $this->formDaftar['klaimId'] ?? 'UM';
        $this->entryId = $this->formDaftar['entryId'] ?? '5';
        $this->statusLanjutan = $this->formDaftar['statusLanjutan'] ?? 'BS';
    }
};
?>

<div>
    <x-modal name="ugd-actions" size="full" height="full" focusable>
        {{-- Isi modal hanya ada saat modal benar-benar dibuka (flag $modalTerbuka; mode create belum
             punya rjNo). Tertutup = LOV pasien/dokter & VClaim tidak ikut di-mount, tutup = dihapus. --}}
        @if ($modalTerbuka)
        <x-dirty-modal-content
            name="ugd-actions"
            event="refresh-after-ugd.saved"
            label="UGD"
            :wireKey="$this->renderKey('modal', [$formMode, $rjNo ?? 'new'])">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data UGD' : 'Tambah Data UGD'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="UGD" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                Kelola pendaftaran dan pelayanan pasien Unit Gawat Darurat.
                <x-slot:badge>
                    <x-badge
                        :variant="$formMode === 'edit' ? 'warning' : 'success'">{{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- Tanggal & Shift (dulu di header) --}}
            <div class="flex flex-wrap items-center gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                <div class="flex gap-4">
                    <div class="flex-1">
                        <x-input-label value="Tanggal Masuk UGD" />
                        <x-text-input wire:model.live="formDaftar.rjDate" class="block w-full"
                            :disabled="$isFormLocked || $formMode === 'edit'" />
                        <x-input-error :messages="$errors->get('formDaftar.rjDate')" class="mt-1" />
                    </div>
                    <div class="w-36">
                        <x-input-label value="Shift" />
                        <x-select-input wire:model.live="formDaftar.shift" class="w-full mt-1" :disabled="$isFormLocked || $formMode === 'edit'">
                            <option value="">-- Shift --</option>
                            <option value="1">Shift 1</option>
                            <option value="2">Shift 2</option>
                            <option value="3">Shift 3</option>
                        </x-select-input>
                        <x-input-error :messages="$errors->get('formDaftar.shift')" class="mt-1" />
                        @if ($shiftMsg = $this->shiftMismatchMessage())
                            <p class="mt-1 text-xs font-medium text-red-600 dark:text-red-400">{{ $shiftMsg }}</p>
                        @endif
                    </div>
                </div>
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20" x-data
                x-on:focus-cari-pasien-ugd.window="$nextTick(() => setTimeout(() => $refs.lovPasienUgd?.querySelector('input')?.focus(), 150))"
                x-on:focus-cari-dokter-ugd.window="$nextTick(() => setTimeout(() => $refs.lovDokterUgd?.querySelector('input')?.focus(), 150))">

                {{-- ASAL RUJUKAN — tanpa ini petugas tak tahu kenapa sebagian isian
                     sudah terisi, dan pada kasus IHS belum terpetakan tak tahu pasien
                     mana yang harus dicari. --}}
                @if ($rujukanMasuk !== [])
                    <div
                        class="max-w-full mx-auto mb-4 px-4 py-3 border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-800">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="text-sm font-semibold text-info-deep dark:text-blue-200">
                                Pendaftaran dari rujukan masuk
                            </span>
                            <span class="text-sm text-info-deep dark:text-blue-200">
                                RS {{ ($rujukanMasuk['perujukNama'] ?? '') !== '' ? $rujukanMasuk['perujukNama'] : ($rujukanMasuk['perujukOrgId'] ?? '-') }}
                                @if (($rujukanMasuk['layananNama'] ?? '') !== '')
                                    &middot; {{ $rujukanMasuk['layananNama'] }}
                                @endif
                                @if (($rujukanMasuk['noPermintaan'] ?? '') !== '')
                                    &middot; No. Permintaan {{ $rujukanMasuk['noPermintaan'] }}
                                @endif
                            </span>
                        </div>

                        @php
                            $statusIhs = $rujukanMasuk['statusIhs'] ?? 'tidakCocok';
                            $pasienBelumDipilih = ($formDaftar['regNo'] ?? '') === '';
                        @endphp
                        @if ($statusIhs === 'ganda')
                            <div class="mt-2 text-sm text-warning-deep dark:text-amber-200">
                                IHS <span class="font-mono">{{ $rujukanMasuk['pasienIhs'] ?? '-' }}</span> dipakai
                                lebih dari satu No. RM:
                                <ul class="mt-1 list-disc list-inside">
                                    @foreach ($rujukanMasuk['kandidatPasienList'] ?? [] as $kandidatPasien)
                                        <li wire:key="kandidat-pasien-{{ $kandidatPasien['regNo'] }}">
                                            No. RM {{ $kandidatPasien['regNo'] }}: {{ $kandidatPasien['regName'] !== '' ? $kandidatPasien['regName'] : '-' }}
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($pasienBelumDipilih && $statusIhs === 'ganda')
                            <p class="mt-1 text-sm text-warning-deep dark:text-amber-200">
                                Pilih pasien yang benar di kolom Cari Pasien. Pendaftaran tetap bisa disimpan.
                            </p>
                        @elseif ($pasienBelumDipilih && $statusIhs === 'gagal')
                            <p class="mt-2 text-sm text-warning-deep dark:text-amber-200">
                                No. RM pasien ini belum dapat diperiksa karena master pasien gagal dibaca. Cari
                                pasiennya di kolom Cari Pasien.
                            </p>
                        @elseif ($pasienBelumDipilih && $statusIhs === 'cocok')
                            <p class="mt-2 text-sm text-warning-deep dark:text-amber-200">
                                Cari pasiennya di kolom Cari Pasien.
                            </p>
                        @elseif ($pasienBelumDipilih)
                            <p class="mt-2 text-sm text-warning-deep dark:text-amber-200">
                                Pasien ini belum terpetakan ke nomor rekam medis — cari pasiennya di kolom
                                Cari Pasien. IHS <span class="font-mono">{{ ($rujukanMasuk['pasienIhs'] ?? '') !== '' ? $rujukanMasuk['pasienIhs'] : '-' }}</span>
                                akan disimpan ke pasien yang Anda pilih, jadi rujukan berikutnya untuk orang
                                yang sama langsung ketemu.
                            </p>
                        @elseif ($rujukanMasuk['pasienDipilihPetugas'] ?? false)
                            <p class="mt-2 text-sm text-info-deep dark:text-blue-200">
                                Pasien dipilih lewat Cari Pasien. Pastikan orangnya sama dengan yang dirujuk.
                            </p>
                        @else
                            <p class="mt-2 text-sm text-info-deep dark:text-blue-200">
                                Pasien dikenali dari IHS <span class="font-mono">{{ $rujukanMasuk['pasienIhs'] ?? '-' }}</span>.
                                Bila ternyata bukan orang yang dimaksud, ganti lewat Cari Pasien.
                            </p>
                        @endif
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-4 max-w-full mx-auto lg:grid-cols-2">

                    {{-- KOLOM KIRI --}}
                    <div
                        class="p-6 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <div>
                            <x-toggle wire:model.live="formDaftar.passStatus" trueValue="N" falseValue="O"
                                label="Pasien Baru" :disabled="$isFormLocked" />
                            <p class="mt-1 text-xs text-muted dark:text-gray-400">Tidak dicentang = Pasien Lama.</p>
                        </div>
                        <div x-ref="lovPasienUgd"
                            x-on:keydown.enter.prevent="$nextTick(() => $refs.lovDokterUgd?.querySelector('input')?.focus())">
                            <livewire:lov.pasien.lov-pasien target="ugdFormPasien" :initialRegNo="$formDaftar['regNo'] ?? ''"
                                :disabled="$isFormLocked || $formMode === 'edit'" />
                            <x-input-error :messages="$errors->get('formDaftar.regNo')" class="mt-1" />
                        </div>
                        <div x-ref="lovDokterUgd">
                            <livewire:lov.dokter.lov-dokter label="Cari Dokter UGD" target="ugdFormDokter"
                                :initialDrId="$formDaftar['drId'] ?? null" :disabled="$isFormLocked" />
                            <x-input-error :messages="$errors->get('formDaftar.drId')" class="mt-1" />
                            <x-input-error :messages="$errors->get('formDaftar.drDesc')" class="mt-1" />
                        </div>
                    </div>

                    {{-- KOLOM KANAN --}}
                    <div
                        class="p-6 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <div>
                            <x-input-label value="Cara Masuk UGD" />
                            <div class="grid grid-cols-2 gap-2 mt-2 sm:grid-cols-3">
                                @foreach ($entryOptions as $entry)
                                    <x-radio-button :label="$entry['entryDesc']" :value="$entry['entryId']" name="entryId"
                                        wire:model.live="entryId" :disabled="$isFormLocked" />
                                @endforeach
                            </div>
                        </div>

                        <div>
                            <x-input-label value="Jenis Klaim" />
                            <div class="grid grid-cols-5 gap-2 mt-2">
                                @foreach ($klaimOptions as $klaim)
                                    <x-radio-button :label="$klaim['klaimDesc']" :value="(string) $klaim['klaimId']" name="klaimId"
                                        wire:model.live="klaimId" :disabled="$isFormLocked" />
                                @endforeach
                            </div>
                            <x-input-error :messages="$errors->get('formDaftar.klaimId')" class="mt-1" />
                        </div>

                        @if (($formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($formDaftar['klaimId'] ?? '') === 'JM')

                            {{-- SEP --}}
                            <div class="space-y-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-info-button type="button" wire:click="openVclaimModal"
                                        class="gap-2 text-xs">
                                        <x-ikon nama="dokumen" />
                                        Kelola SEP BPJS
                                    </x-info-button>

                                    @if (!empty($formDaftar['sep']['noSep']))
                                        <x-cetak-button wire:click="cetakSEP" title="Cetak SEP" />
                                        <div
                                            class="flex items-center gap-2 px-3 py-1 text-xs text-green-700 bg-green-100 rounded-full dark:bg-green-900/30 dark:text-green-300">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            SEP: {{ $formDaftar['sep']['noSep'] }}
                                        </div>
                                    @elseif (!empty($formDaftar['sep']['reqSep']))
                                        {{-- Insert SEP gagal / belum dicoba: reqSep tersimpan sebagai draft, dicoba lagi tiap Simpan --}}
                                        <div
                                            class="flex items-center gap-2 px-3 py-1 text-xs text-amber-800 bg-amber-100 rounded-full dark:bg-amber-900/30 dark:text-amber-300">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M12 9v2m0 4h.01M4.93 19h14.14c1.54 0 2.5-1.67 1.73-3L13.73 4a2 2 0 00-3.46 0L3.2 16c-.77 1.33.19 3 1.73 3z" />
                                            </svg>
                                            Draft SEP tersimpan, belum terbit di BPJS — dicoba lagi saat Simpan
                                        </div>
                                    @endif
                                </div>

                                @if (!empty($formDaftar['sep']['noSep']))
                                    <div
                                        class="flex items-center gap-2 px-3 py-2 text-sm border border-blue-200 rounded-lg bg-blue-50 dark:bg-blue-900/20 dark:border-blue-800">
                                        <svg class="w-5 h-5 text-blue-500 shrink-0" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <div class="flex-1">
                                            <span class="text-xs font-medium text-blue-700 dark:text-blue-300">SEP
                                                Aktif:</span>
                                            <span
                                                class="ml-2 font-mono text-sm font-semibold text-blue-800 dark:text-blue-200">{{ $formDaftar['sep']['noSep'] }}</span>
                                        </div>
                                        <span class="text-xs text-blue-600 dark:text-blue-400">
                                            {{ Carbon::parse($formDaftar['sep']['resSep']['tglSEP'] ?? now())->format('d/m/Y') }}
                                        </span>
                                    </div>
                                @endif

                                <livewire:pages::transaksi.ugd.daftar-ugd.vclaim-ugd-actions :rjNo="$rjNo ?? null"
                                    wire:key="vclaim-ugd-actions-{{ $rjNo ?? 'new' }}" />

                                <div>
                                    <x-input-label value="No SEP" />
                                    <x-text-input wire:model.live="formDaftar.sep.noSep" class="block w-full mt-1"
                                        :disabled="$isFormLocked" />
                                </div>
                            </div>
                        @endif

                        @if (!empty($formDaftar['kddrbpjs']))
                            <div
                                class="px-3 py-2 text-xs border border-hairline rounded-lg bg-surface-soft dark:bg-gray-800 dark:border-gray-700">
                                <span class="font-semibold">Kode Dr BPJS:</span> {{ $formDaftar['kddrbpjs'] }}
                                <span class="ml-3 font-semibold">Kode Poli BPJS:</span>
                                {{ $formDaftar['kdpolibpjs'] ?? '-' }}
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-between gap-3">
                    <a href="{{ route('master.pasien') }}" wire:navigate>
                        <x-ghost-button type="button">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                            </svg>
                            Master Pasien
                        </x-ghost-button>
                    </a>
                    <div class="flex gap-3">
                        <x-secondary-button x-on:click="tryClose()">
                            <x-ikon nama="batal" />
                            Batal
                        </x-secondary-button>
                        {{-- Guard sekali-klik: wire:loading.attr="disabled" punya jendela
                             sepersekian detik sebelum atribut terpasang — double-click cepat
                             bisa mengirim save() dua kali (pasien terdaftar ganda). Flag
                             dataset.busy menahan klik kedua sampai request pertama selesai. --}}
                        <x-primary-button class="min-w-[120px]"
                            x-on:click.prevent="if ($el.dataset.busy) return; $el.dataset.busy = '1'; $wire.save().finally(() => { delete $el.dataset.busy })"
                            wire:loading.attr="disabled" :disabled="$isFormLocked">
                            <span wire:loading.remove>
                                <x-ikon nama="simpan" class="inline mr-1 -ml-1" />
                                {{ $isFormLocked ? 'Read Only' : 'Simpan' }}
                            </span>
                            <span wire:loading><x-loading /> Menyimpan...</span>
                        </x-primary-button>
                    </div>
                </div>
            </div>

        </x-dirty-modal-content>
        @endif
    </x-modal>

    {{-- Cetak SEP --}}
    <livewire:pages::components.modul-dokumen.bpjs.cetak-sep.cetak-sep wire:key="cetak-sep-ugd" />

    {{-- iDRG (E-Klaim) Modal --}}
</div>

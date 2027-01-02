<?php
// resources/views/pages/transaksi/ri/daftar-ri/daftar-ri-actions.blade.php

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
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\OracleLob;
use App\Support\LogPerubahan;
use App\Support\NomorPelayanan;
use App\Support\Kamar\PemicuSinkronKamar;
use Illuminate\Validation\ValidationException;
use App\Http\Traits\Txn\RujukanMasuk\RujukanMasukTrait;

new class extends Component {
    // CATATAN: SEP/SPRI RI dibuat dari komponen vclaim-ri-actions (modal terpisah),
    // bukan dari sini — komponen ini hanya menerima event sep-generated-ri/spri-generated-ri.
    use EmrRITrait, MasterPasienTrait, WithRenderVersioningTrait, RujukanMasukTrait;

    #[Locked] // klien tak bisa membalik mode untuk lolos cek Ubah
    public string $formMode = 'create';
    public bool $isFormLocked = false;
    // Guard @if isi modal: true hanya selama modal terbuka (create maupun edit). riHdrNo
    // tidak bisa dipakai sebagai penanda karena mode create belum punya nomor.
    public bool $modalTerbuka = false;

    public ?string $riHdrNo = null;
    /**
     * MODEL FORM pendaftaran RI — bukan dokumen EMR. Pola sama dengan daftar-rj-actions
     * (1af09b7b) & daftar-ugd-actions (b76b4cd1): saat `create` isinya template header,
     * saat `edit` dulu diisi dokumen UTUH padahal penyimpanan hanya menyalin balik
     * $allowedFields.
     */
    public array $formDaftar = [];

    /**
     * Kunci yang boleh tinggal di model form = union dari: (a) $allowedFields saat simpan,
     * (b) kunci getDefaultRITemplate(), (c) `levelingDokter` yang HANYA dibaca untuk
     * menampilkan daftar dokter leveling.
     */
    private const KUNCI_FORM = [
        'riHdrNo', 'regNo', 'regName', 'drId', 'drDesc', 'poliId', 'poliDesc',
        'entryId', 'entryDesc', 'entryDate', 'exitDate', 'bangsalId', 'bangsalDesc',
        'roomId', 'roomDesc', 'bedNo', 'klaimId', 'klaimDesc', 'klaimStatus', 'riStatus',
        'ermStatus', 'shift', 'noAntrian', 'noBooking', 'slCodeFrom', 'noReferensi',
        'sep', 'spri', 'kddrbpjs', 'kdpolibpjs', 'statusAdminAge', 'adminAge',
        'kasusPolisi', 'k14th', 'kPolisi', 'pengkajianAwalPasienRawatInap',
    ];
    public array $dataPasien = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal', 'pasien', 'dokter', 'bangsal'];

    /* ---- Klaim ---- */
    public string $klaimId = 'UM';
    public array $klaimOptions = [['klaimId' => 'UM', 'klaimDesc' => 'UMUM'], ['klaimId' => 'JM', 'klaimDesc' => 'BPJS'], ['klaimId' => 'JR', 'klaimDesc' => 'JASA RAHARJA'], ['klaimId' => 'JML', 'klaimDesc' => 'Asuransi Lain'], ['klaimId' => 'KR', 'klaimDesc' => 'Kronis']];

    /* ---- Cara Masuk ---- */
    public string $entryId = '1';
    public array $entryOptions = [];

    /**
     * Janji rujukan masuk RAWAT INAP yang sedang dipakai mendaftarkan pasien ini.
     *
     * Kosong = pendaftaran biasa. Terisi hanya lewat daftar tunggu "Rujukan Masuk"
     * di toolbar /ri/daftar (pola sama dengan Pendaftaran UGD). Baru berakibat
     * SETELAH kunjungannya tersimpan: node `rujukanMasuk` masuk ke JSON RI (dibaca
     * Encounter RI untuk basedOn), janjinya ditandai terpakai, dan IHS-nya ditulis
     * balik ke master pasien.
     */
    #[Locked]
    public array $rujukanMasuk = [];

    /* ---- Admin Usia & Kasus Polisi ---- */
    public bool $statusAdminAge = false; // toggle: kenakan biaya admin usia
    public bool $kasusPolisi = false; // toggle: kasus polisi / medikolegal

    /* ---- Bangsal / Ruang / Bed — via LOV Room ---- */
    public string $bangsalId = '';
    public array $bangsalOptions = [];
    // roomOptions & bedOptions tidak lagi dipakai — diganti lov-room component

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['modal', 'pasien', 'dokter', 'bangsal']);
        $this->formDaftar = $this->getDefaultRITemplate();

        // Cara Masuk RI pakai master rsmst_entrytypes (bukan rsmst_entryugds — itu master UGD).
        // rstxn_rihdrs.entry_id + view rsview_rihdrs (display) keduanya bersemantik entrytypes.
        $this->entryOptions = DB::table('rsmst_entrytypes')->select('entry_id', 'entry_desc')->orderBy('entry_id')->get()->map(fn($entryType) => ['entryId' => (string) $entryType->entry_id, 'entryDesc' => $entryType->entry_desc])->toArray();

        // bangsalOptions tidak lagi diload di sini — lov-room sudah handle pencarian kamar+bed
    }

    /* ===============================
     | OPEN CREATE
     =============================== */
    /**
     * @param  array  $rujukanMasuk  bahan dari daftar tunggu rujukan masuk rawat inap;
     *                               kosong untuk pendaftaran biasa.
     */
    #[On('daftar-ri.create.open')]
    #[Authorize('ri.daftar.tambah')]
    public function openCreate(array $rujukanMasuk = []): void
    {
        $this->resetForm();
        $this->formMode = 'create';
        $this->resetValidation();
        $this->formDaftar = $this->getDefaultRITemplate();

        $now = Carbon::now();
        $this->formDaftar['entryDate'] = $now->format('d/m/Y H:i:s');

        // Sebelum entryId dipindah ke formDaftar: rujukan mengubah Cara Masuk.
        $this->terapkanRujukanMasuk($rujukanMasuk);

        $this->formDaftar['entryId'] = $this->entryId;
        $this->formDaftar['entryDesc'] = collect($this->entryOptions)->firstWhere('entryId', $this->entryId)['entryDesc'] ?? '';

        $findShift = DB::table('rstxn_shiftctls')
            ->select('shift')
            ->whereNotNull('shift_start')
            ->whereNotNull('shift_end')
            ->whereRaw('? BETWEEN shift_start AND shift_end', [$now->format('H:i:s')])
            ->first();
        $this->formDaftar['shift'] = (string) ($findShift?->shift ?? 1);

        $this->modalTerbuka = true;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'ri-actions');

        // Pasien rujukan yang IHS-nya sudah terpetakan tak perlu dicari lagi.
        $this->dispatch(($this->formDaftar['regNo'] ?? '') !== '' ? 'focus-cari-dokter-ri' : 'focus-cari-pasien-ri');
    }

    /**
     * Isi form dari janji rujukan masuk rawat inap yang pasiennya baru tiba.
     *
     * Yang diisi hanya yang berasal dari rujukan: identitas pasien (bila IHS-nya
     * sudah terpetakan) dan Cara Masuk "RUMAH SAKIT LAIN". Kamar, DPJP, dan klaim
     * tetap diisi petugas. Pasien yang IHS-nya belum terpetakan dibiarkan kosong,
     * bukan ditebak dari nama — nama dari SATUSEHAT hampir selalu tidak ada.
     */
    private function terapkanRujukanMasuk(array $rujukanMasuk): void
    {
        if ($rujukanMasuk === []) {
            return;
        }

        $this->rujukanMasuk = $rujukanMasuk;

        // Cara Masuk dicari dari master lewat teksnya, bukan dipatok angka: id bisa
        // berbeda antar environment (rsmst_entrytypes tak punya penanda rujukan).
        $caraMasukRumahSakitLain = collect($this->entryOptions)
            ->first(fn(array $pilihan): bool => str_contains(strtoupper((string) ($pilihan['entryDesc'] ?? '')), 'RUMAH SAKIT LAIN'));

        if ($caraMasukRumahSakitLain) {
            $this->entryId = (string) $caraMasukRumahSakitLain['entryId'];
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
    #[On('daftar-ri.edit.open')]
    #[Authorize('ri.daftar.ubah')]
    public function openEdit(string $riHdrNo): void
    {
        $this->resetForm();
        $this->riHdrNo = $riHdrNo;
        $this->formMode = 'edit';
        $this->resetValidation();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        if ($this->checkRIStatus($riHdrNo)) {
            $this->isFormLocked = true;
            $this->dispatch('toast', type: 'warning', message: 'Data RI ini sudah selesai dan tidak bisa diubah.');
        }

        // Hanya kunci milik form yang ditahan — cabang EMR tidak ikut ke snapshot.
        $this->formDaftar = array_intersect_key($data, array_flip(self::KUNCI_FORM));
        $this->dataPasien = $this->findDataMasterPasien($this->formDaftar['regNo'] ?? '');
        $this->syncFromDataDaftarRI();

        $this->modalTerbuka = true;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'ri-actions');
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'ri-actions');
    }

    /* ===============================
     | SAVE
     =============================== */
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'ri.daftar.tambah' : 'ri.daftar.ubah');

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        $this->setDataPrimer();

        try {
            $this->validateDataRI();
        } catch (ValidationException $e) {
            $firstError = collect($e->errors())->flatten()->first() ?? 'Data belum lengkap/valid.';
            $this->dispatch('toast', type: 'error', message: $firstError);
            throw $e;
        }

        $riHdrNo = $this->formDaftar['riHdrNo'] ?? null;
        if (!$riHdrNo) {
            $this->dispatch('toast', type: 'error', message: 'Nomor RI Header tidak valid.');
            return;
        }

        // Cek lockstatus pasien — hanya saat create (bukan edit)
        if ($this->formMode === 'create') {
            $lockError = $this->checkLockStatus($this->formDaftar['regNo'] ?? '');
            if ($lockError) {
                $this->dispatch('toast', type: 'error', message: $lockError);
                return;
            }
        }

        try {
            $message = '';
            // Kamar sebelum disimpan (mode edit) — kamar lama ikut dilaporkan ke Aplicares/SIRS bila berganti.
            $kamarSebelumSimpan = $this->formMode === 'create' ? '' : (string) (DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->value('room_id') ?? '');
            if ($this->formMode === 'create') {
                // Global lock + retry: cegah rihdr_no kembar antar request (PK RSTXN_RIHDRS)
                // dan toleransi race lintas-sistem (legacy Oracle Dev 6i bypass app-lock).
                $maxAttempts = 5;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    try {
                        Cache::lock('lock:rihdrno-seq', 15)->block(5, function () use (&$message, &$riHdrNo) {
                            DB::transaction(function () use (&$message, &$riHdrNo) {
                                // Guard otoritatif anti-duplikat: checkLockStatus() di awal
                                // save() berjalan DI LUAR lock, jadi dua request kembar
                                // (double submit) bisa sama-sama lolos. Di sini mereka
                                // antre — yang menang set lockstatus='RI', yang kalah
                                // terdeteksi dan ditolak.
                                $lockError = $this->checkLockStatus($this->formDaftar['regNo'] ?? '');
                                if ($lockError) {
                                    throw new \RuntimeException($lockError . ' Pendaftaran ganda dibatalkan.');
                                }

                                $riHdrNo = (string) ((int) DB::table('rstxn_rihdrs')->max('rihdr_no') + 1);
                                $this->formDaftar['riHdrNo'] = $riHdrNo;
                                $this->pasangNodeRujukanMasuk();
                                DB::table('rstxn_rihdrs')->insert($this->buildPayload($riHdrNo, 'create'));
                                $this->updateJsonData($riHdrNo);
                                $this->insertTrfRoom($riHdrNo);
                                $this->updateLockStatus($this->formDaftar['regNo'], 'RI');
                                $message = 'Data RI berhasil disimpan.';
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
                // penandaannya gagal, jadi kegagalannya dilaporkan terpisah.
                if ($this->rujukanMasuk !== []) {
                    $this->tautkanJanjiRujukan($riHdrNo);
                }
            } else {
                DB::transaction(function () use ($riHdrNo, &$message) {
                    $this->lockRIRow($riHdrNo);
                    // Layar lain bisa lebih dulu mengisi nomor sejak form ini dibaca — pakai yang tersimpan.
                    $this->formDaftar['noBooking'] = NomorPelayanan::ambilNomorYangSudahAda(NomorPelayanan::LAYANAN_RI, $riHdrNo) ?? $this->formDaftar['noBooking'];
                    DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->update($this->buildPayload($riHdrNo, 'update'));
                    $this->updateJsonData($riHdrNo);
                    $message = 'Data RI berhasil diperbarui.';
                });
            }

            // Ketersediaan TT kamar terdampak → Aplicares/SIRS lewat antrean berjeda, tanpa toast.
            PemicuSinkronKamar::jadwalkan('', [$kamarSebelumSimpan, (string) ($this->formDaftar['roomId'] ?? '')]);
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
     | Hanya kolom yang ADA di tabel RSTXN_RIHDRS yang dimasukkan.
     | Field seperti noAntrian, slCodeFrom, noReferensi,
     | bangsalId, poliId disimpan di JSON (datadaftarri_json) saja.
     =============================== */
    private function buildPayload(int|string $riHdrNo, string $mode): array
    {
        $entryDateRaw = $this->formDaftar['entryDate'] ?? Carbon::now()->format('d/m/Y H:i:s');

        $base = [
            // ── Primary Key ──────────────────────────────────────────────
            'rihdr_no' => $riHdrNo,

            // ── Identitas & Waktu ─────────────────────────────────────────
            'reg_no' => $this->formDaftar['regNo'] ?? '',
            'nobooking' => $this->formDaftar['noBooking'] ?? '',
            'entry_date' => DB::raw("to_date('{$entryDateRaw}','dd/mm/yyyy hh24:mi:ss')"),
            'entry_id' => $this->formDaftar['entryId'] ?? '1',
            'shift' => $this->formDaftar['shift'] ?? 1,

            // ── Dokter & Kamar ────────────────────────────────────────────
            'dr_id' => $this->formDaftar['drId'] ?? '',
            'room_id' => $this->formDaftar['roomId'] ?? '',
            'bed_no' => $this->formDaftar['bedNo'] ?? '',

            // ── Klaim & SEP ───────────────────────────────────────────────
            'klaim_id' => $this->formDaftar['klaimId'] ?? 'UM',
            'vno_sep' => $this->formDaftar['sep']['noSep'] ?? '',

            // ── Status ────────────────────────────────────────────────────
            'ri_status' => $this->formDaftar['riStatus'] ?? 'I',
            'erm_status' => $this->formDaftar['ermStatus'] ?? 'A',

            // ── Admin RI ──────────────────────────────────────────────────
            // ⚠️  admin_status BUKAN flag — itu NOMINAL "Admin Status RI"
            //     (rsmst_parameters par_id=2 = 50.000). Dijumlahkan sebagai uang di
            //     kasir-ri (sumAdminStatus) dan PendapatanRsTrait
            //     (NVL(h.admin_age,0) + NVL(h.admin_status,0) + ...).
            //
            //     Dulu ditulis '1'/'0' seolah flag & diikatkan ke toggle admin USIA —
            //     dua tarif berbeda dikendalikan satu toggle. Akibatnya: toggle OFF →
            //     admin RS 50.000 hilang dari tagihan & laporan pendapatan (65 record
            //     ber-admin_status=0 per 2026-07); toggle ON → RS menagih Rp 1.
            //     Riwayat kolom membuktikan ia tarif: 20.000 (s/d 2012) → 30.000
            //     (s/d 2018) → 50.000 (35.643 record). Nilai '1' tak pernah ada.
            //
            //     admin_status selalu dikenakan; yang bergantung usia adalah admin_age
            //     (par_id=3 "ADMIN USIA 14+" = 25.000) lewat toggle $statusAdminAge.
            'admin_status' => (int) (DB::table('rsmst_parameters')->where('par_id', 2)->value('par_value') ?? 0),
            'admin_age' => $this->formDaftar['adminAge'] ?? 0,

            // ── Kasus Polisi ──────────────────────────────────────────────
            // POLICE_CASE: '1' = kasus polisi/medikolegal, '0' = tidak
            'police_case' => $this->kasusPolisi ? '1' : '0',

            // ── JSON Payload (seluruh dataDaftarRi) ───────────────────────
            // Semua field yang tidak punya kolom sendiri (noReferensi,
            // bangsalId, poliId, dll) disimpan di sini.
            'datadaftarri_json' => json_encode($this->formDaftar, JSON_UNESCAPED_UNICODE),
        ];

        if ($mode === 'create') {
            // Default saat pendaftaran baru
            $base['ri_total'] = 0;
            $base['ri_diskon'] = 0;
            $base['ri_bayar'] = 0;
            $base['ri_titip'] = 0;
            $base['status_pulang'] = null;
            $base['exit_date'] = null;
            $base['move_date'] = null;
            $base['police_case'] = $this->kasusPolisi ? '1' : '0';
            $base['pneumonia'] = '0';
            $base['plebitis'] = '0';
            $base['sepsis'] = '0';
            $base['dekubitus'] = '0';
            $base['ilo'] = '0';
            $base['isk'] = '0';
            $base['push_antrian_bpjs_status'] = '0';
            $base['trf_gudang_status'] = '0';
        }

        return $base;
    }

    /* ===============================
     | SET DATA PRIMER
     | Mengisi field yang dibutuhkan sebelum validate & save.
     | noAntrian: disimpan ke JSON saja (tidak ada kolomnya di tabel).
     | noBooking: kolom nobooking + JSON.
     =============================== */
    private function setDataPrimer(): void
    {
        $data = &$this->formDaftar;
        $data['entryId'] = $this->entryId;
        $data['entryDesc'] = collect($this->entryOptions)->firstWhere('entryId', $this->entryId)['entryDesc'] ?? '';
        $data['bangsalId'] = $this->bangsalId;

        // riHdrNo: generate placeholder agar lolos validasi — rihdr_no asli di-generate
        // ulang di dalam Cache::lock('lock:rihdrno-seq') + DB::transaction saat insert.
        if (empty($data['riHdrNo'])) {
            $maxNo = DB::table('rstxn_rihdrs')->max('rihdr_no');
            $data['riHdrNo'] = ($maxNo ?? 0) + 1;
        }

        // noBooking: kolom nobooking + JSON; noAntrian: JSON saja
        // Nomor yang sudah keluar dipakai terus: saat edit acuannya tabel, bukan isi form.
        // Nomor baru hanya dibuat kalau memang belum ada.
        $nomorPelayanan = null;
        if ($this->formMode === 'edit') {
            $nomorPelayanan = NomorPelayanan::ambilNomorYangSudahAda(NomorPelayanan::LAYANAN_RI, $data['riHdrNo'] ?? null);
        } elseif (NomorPelayanan::nomorFormBolehDipakai(NomorPelayanan::LAYANAN_RI, $data['noBooking'] ?? null)) {
            $nomorPelayanan = $data['noBooking'];
        }
        $data['noBooking'] = $nomorPelayanan ?? NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RI);
        if (empty($data['noAntrian'])) {
            $tglAntrian = Carbon::createFromFormat('d/m/Y H:i:s', $data['entryDate'])->format('dmY');
            $count = DB::table('rstxn_rihdrs')
                ->where('dr_id', $data['drId'])
                ->whereRaw("to_char(entry_date,'ddmmyyyy') = ?", [$tglAntrian])
                ->count();
            $data['noAntrian'] = $count + 1;
        }

        // Sync toggle flags ke dataDaftarRi agar ikut ke JSON
        $data['statusAdminAge'] = $this->statusAdminAge ? '1' : '0';
        $data['kasusPolisi'] = $this->kasusPolisi ? '1' : '0';
    }

    protected function rules(): array
    {
        return [
            'formDaftar.regNo' => 'bail|required|exists:rsmst_pasiens,reg_no',
            'formDaftar.drId' => 'required|exists:rsmst_doctors,dr_id',
            'formDaftar.drDesc' => 'required|string',
            'formDaftar.entryDate' => 'required|date_format:d/m/Y H:i:s',
            'formDaftar.riHdrNo' => 'required|numeric',
            'formDaftar.roomId' => 'required|exists:rsmst_rooms,room_id',
            'formDaftar.bedNo' => 'required',
            'formDaftar.shift' => 'required|in:1,2,3',
            'formDaftar.riStatus' => 'required|in:I,P,F',
            'formDaftar.klaimId' => 'required|exists:rsmst_klaimtypes,klaim_id',
            // bangsalId: tidak ada kolom BANGSAL_ID di RSTXN_RIHDRS → tidak divalidasi DB-level
            // noAntrian, noReferensi, slCodeFrom: disimpan di JSON saja
        ];
    }

    protected function messages(): array
    {
        return [
            'formDaftar.regNo.required' => ':attribute wajib dipilih.',
            'formDaftar.regNo.exists' => ':attribute tidak ditemukan di master.',
            'formDaftar.drId.required' => ':attribute wajib dipilih.',
            'formDaftar.drId.exists' => ':attribute tidak ditemukan di master.',
            'formDaftar.drDesc.required' => ':attribute wajib diisi.',
            'formDaftar.entryDate.required' => ':attribute wajib diisi.',
            'formDaftar.entryDate.date_format' => 'Format tanggal masuk harus dd/mm/yyyy hh:mm:ss.',
            'formDaftar.riHdrNo.required' => ':attribute belum ter-generate.',
            'formDaftar.riHdrNo.numeric' => ':attribute harus numerik.',
            'formDaftar.roomId.required' => ':attribute wajib dipilih.',
            'formDaftar.roomId.exists' => 'Ruangan tidak ditemukan di master.',
            'formDaftar.bedNo.required' => ':attribute wajib dipilih.',
            'formDaftar.shift.required' => ':attribute wajib dipilih.',
            'formDaftar.shift.in' => ':attribute harus 1, 2, atau 3.',
            'formDaftar.riStatus.required' => ':attribute wajib dipilih.',
            'formDaftar.riStatus.in' => ':attribute tidak valid.',
            'formDaftar.klaimId.required' => ':attribute wajib dipilih.',
            'formDaftar.klaimId.exists' => ':attribute tidak ditemukan di master.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formDaftar.regNo' => 'Pasien',
            'formDaftar.drId' => 'Dokter',
            'formDaftar.drDesc' => 'Nama dokter',
            'formDaftar.entryDate' => 'Tanggal masuk',
            'formDaftar.riHdrNo' => 'Nomor RI',
            'formDaftar.roomId' => 'Ruangan / kamar',
            'formDaftar.bedNo' => 'Bed',
            'formDaftar.shift' => 'Shift',
            'formDaftar.riStatus' => 'Status RI',
            'formDaftar.klaimId' => 'Jenis klaim',
        ];
    }

    /* ===============================
     | VALIDATE DATA RI
     | Hanya validasi field yang wajib diisi user.
     | Field seperti slCodeFrom, noReferensi hanya di JSON — tidak divalidasi DB-level.
     =============================== */
    private function validateDataRI(): void
    {
        $this->validate();
    }

    /* ===============================
     | UPDATE JSON DATA
     | Menyimpan seluruh dataDaftarRi ke kolom datadaftarri_json.
     | Kolom ini adalah "catch-all" untuk field yang tidak punya kolom sendiri.
     =============================== */
    /**
     * Field yang perubahannya layak muncul di Log Aktivitas, beserta labelnya.
     * Subset dari $allowedFields — field teknis sengaja tidak diikutkan.
     * bedNo TIDAK didaftarkan: nomor bed memang disembunyikan dari tampilan &
     * cetakan (cukup kamar), dan Log Aktivitas termasuk tampilan.
     */
    private const LABEL_LOG_RI = [
        'bangsalDesc' => 'Bangsal',
        'roomDesc'    => 'Kamar',
        'drDesc'      => 'Dokter',
        'klaimId'     => 'Klaim',
        'entryDesc'   => 'Cara Masuk',
        'entryDate'   => 'Waktu masuk',
        'shift'       => 'Shift',
        'poliDesc'    => 'Poli asal',
        'noReferensi' => 'No. Referensi',
        'kasusPolisi' => 'Kasus polisi',
    ];

    private function updateJsonData(int|string $riHdrNo): void
    {
        $allowedFields = ['regNo', 'drId', 'drDesc', 'klaimId', 'klaimStatus', 'entryId', 'entryDesc', 'entryDate', 'shift', 'noAntrian', 'noBooking', 'slCodeFrom', 'riStatus', 'ermStatus', 'bangsalId', 'bangsalDesc', 'roomId', 'roomDesc', 'bedNo', 'noReferensi', 'sep', 'spri', 'poliId', 'poliDesc', 'kddrbpjs', 'kdpolibpjs', 'statusAdminAge', 'adminAge', 'kasusPolisi'];

        if ($this->formMode === 'create') {
            // Sudah di-handle oleh buildPayload via datadaftarri_json
            // updateJsonRI() dari EmrRITrait dipanggil jika trait itu juga update via ORM
            $this->updateJsonRI((int) $riHdrNo, $this->formDaftar);

            $asalRujukan = '';
            if ($this->rujukanMasuk !== []) {
                $asalRujukan = ' - dari rujukan masuk '
                    . (($this->rujukanMasuk['noPermintaan'] ?? '') ?: ($this->rujukanMasuk['taskId'] ?? '-'))
                    . ' RS ' . (($this->rujukanMasuk['perujukNama'] ?? '') ?: ($this->rujukanMasuk['perujukOrgId'] ?? '-'));
            }

            $this->appendAdminLogRI((int) $riHdrNo, 'Pendaftaran RI - '
                . ($this->formDaftar['bangsalDesc'] ?? '-') . ' / '
                . ($this->formDaftar['roomDesc'] ?? '-') . ', '
                . ($this->formDaftar['drDesc'] ?? '-') . ', klaim '
                . ($this->formDaftar['klaimId'] ?? '-') . $asalRujukan);

            return;
        }

        // GUARD anti data-loss: kalau kolom JSON ADA tapi gagal di-decode
        // (CLOB rusak/terpotong), findDataRI fallback ke template kosong (tanpa
        // EMR) — kalau diteruskan, data EMR tertimpa hilang. Maka batalkan.
        $rawJson = OracleLob::read(
            DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->value('datadaftarri_json'),
            'rstxn_rihdrs', 'rihdr_no', $riHdrNo, 'datadaftarri_json',
        );
        if (trim($rawJson) !== '') {
            $decoded = json_decode($rawJson, true);
            $rawValid = is_array($decoded) && isset($decoded['riHdrNo']) && (int) $decoded['riHdrNo'] === (int) $riHdrNo;
            if (! $rawValid) {
                throw new \RuntimeException('Data RI existing gagal dibaca (JSON rusak/terpotong). Simpan dibatalkan agar data EMR tidak hilang — muat ulang halaman lalu coba lagi.');
            }
        }

        // Edit: merge field yang boleh diubah ke data existing
        $existing = $this->findDataRI($riHdrNo);
        if (empty($existing)) {
            throw new \RuntimeException('Data RI tidak ditemukan saat update JSON, simpan dibatalkan.');
        }
        // Potret sebelum digabung — dasar pembanding untuk log perubahan.
        $sebelum = $existing;

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $this->formDaftar)) {
                $existing[$field] = $this->formDaftar[$field];
            }
        }
        $this->updateJsonRI((int) $riHdrNo, $existing);

        // Juga update kolom datadaftarri_json langsung (jika EmrRITrait belum handle)
        DB::table('rstxn_rihdrs')
            ->where('rihdr_no', $riHdrNo)
            ->update(['datadaftarri_json' => json_encode($existing, JSON_UNESCAPED_UNICODE)]);

        // WAJIB sesudah update() langsung di atas. Kalau ditaruh sebelumnya, tulisan
        // mentah itu menimpa JSON dengan $existing yang belum memuat entri log —
        // lognya hilang tanpa jejak.
        $ringkasan = LogPerubahan::ringkas($sebelum, $existing, self::LABEL_LOG_RI);
        if ($ringkasan !== '') {
            $this->appendAdminLogRI((int) $riHdrNo, 'Ubah pendaftaran RI - ' . $ringkasan);
        }
    }

    /**
     * Jejak rujukan di JSON kunjungan RI — node yang dibaca Encounter RI
     * (BasedOnRujukanMasukTrait) untuk mengisi basedOn. Bentuknya sama dengan
     * node yang ditulis Pendaftaran UGD; serviceRequestId sengaja kosong karena
     * rujukan resminya baru diterbitkan perujuk SESUDAH kita setuju.
     */
    private function pasangNodeRujukanMasuk(): void
    {
        if ($this->rujukanMasuk === []) {
            return;
        }

        $this->formDaftar['rujukanMasuk'] = [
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

    /**
     * Tutup lingkaran janji rujukan → kunjungan RI nyata (pola tautkanJanjiRujukan UGD).
     * Tak satu pun kegagalannya boleh menjatuhkan pendaftaran yang sudah tersimpan.
     */
    private function tautkanJanjiRujukan(int|string $riHdrNo): void
    {
        $nomorJanji = (int) ($this->rujukanMasuk['rujukanMasukNo'] ?? 0);
        $regNo = (string) ($this->formDaftar['regNo'] ?? '');

        if ($nomorJanji <= 0 || $regNo === '') {
            return;
        }

        $penandaan = $this->tandaiRujukanMasukDidaftarkan($nomorJanji, [
            'regNo' => $regNo,
            'jenis' => 'ri',
            'noKunjungan' => (int) $riHdrNo,
        ]);

        if ($penandaan['sudahAda']) {
            $this->dispatch('toast', type: 'warning', message: 'Janji rujukan ini sudah dipakai kunjungan No. ' . ($penandaan['noKunjungan'] ?? '-') . '. Pendaftaran barusan kemungkinan dobel — periksa dan batalkan salah satunya.', duration: 10000);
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

    private function afterSave(string $message): void
    {
        // Dispatch toast SEBELUM sync/close supaya tetap ter-queue jika step berikutnya lempar.
        $this->dispatch('toast', type: 'success', message: $message);

        if ($this->formMode === 'edit') {
            $this->syncFromDataDaftarRI();
        }
        $this->closeModal();
        $this->dispatch('refresh-after-ri.saved');
    }

    private function handleDatabaseError(QueryException $e): void
    {
        $code = $e->errorInfo[1] ?? 0;
        $map = [1 => 'Duplikasi data.', 1400 => 'Field wajib kosong.', 2291 => 'Referensi tidak valid.', 2292 => 'Data sedang digunakan.'];
        $this->dispatch('toast', type: 'error', message: $map[$code] ?? 'Kesalahan database: ' . $e->getMessage());
    }

    /* ===============================
     | CHECK LOCK STATUS PASIEN
     | Sebelum insert RI, pastikan pasien tidak sedang terdaftar di RJ/RI/UGD.
     | Mengembalikan string error jika ada konflik, null jika aman.
     =============================== */
    private function checkLockStatus(string $regNo): ?string
    {
        if (empty($regNo)) {
            return 'Nomor registrasi pasien tidak valid.';
        }

        $pasien = DB::table('rsmst_pasiens')->where('reg_no', $regNo)->select('lockstatus', 'reg_name')->first();

        if (!$pasien) {
            return 'Data pasien tidak ditemukan.';
        }

        $nama = $pasien->reg_name ?? $regNo;
        $lock = strtoupper($pasien->lockstatus ?? '');

        return match ($lock) {
            'RJ' => "Pasien atas nama {$nama} sudah terdaftar di Rawat Jalan.",
            'RI' => "Pasien atas nama {$nama} sudah terdaftar di Rawat Inap.",
            'UGD' => "Pasien atas nama {$nama} sudah terdaftar di UGD.",
            default => null, // aman, boleh lanjut
        };
    }

    /* ===============================
     | INSERT RSMST_TRFROOMS
     | Dijalankan di dalam DB transaction setelah insert rstxn_rihdrs.
     | Mengambil harga kamar dari rsmst_rooms, lalu insert ke rsmst_trfrooms.
     =============================== */
    private function insertTrfRoom(int|string $riHdrNo): void
    {
        $roomId = $this->formDaftar['roomId'] ?? '';
        $bedNo = $this->formDaftar['bedNo'] ?? '';
        $regNo = $this->formDaftar['regNo'] ?? '';

        if (empty($roomId)) {
            return; // tidak ada kamar → skip (seharusnya sudah tervalidasi)
        }

        // Ambil harga kamar dari master
        $room = DB::table('rsmst_rooms')->where('room_id', $roomId)->select('room_price', 'perawatan_price', 'common_service')->first();

        $rPrice = $room->room_price ?? 0;
        $pPrice = $room->perawatan_price ?? 0;
        $cService = $room->common_service ?? 0;

        // Nomor transfer kamar: ambil MAX + 1 (Oracle-safe)
        $maxTrfr = DB::table('rsmst_trfrooms')->max('trfr_no');
        $nextTrfr = ($maxTrfr ?? 0) + 1;

        // entry_date dari dataDaftarRi sudah format d/m/Y H:i:s — convert untuk Oracle
        $entryDateRaw = $this->formDaftar['entryDate'] ?? Carbon::now()->format('d/m/Y H:i:s');

        DB::table('rsmst_trfrooms')->insert([
            'trfr_no' => $nextTrfr,
            'rihdr_no' => $riHdrNo,
            'room_id' => $roomId,
            'start_date' => DB::raw("to_date('{$entryDateRaw}','dd/mm/yyyy hh24:mi:ss')"),
            'bed_no' => $bedNo,
            'room_price' => $rPrice,
            'perawatan_price' => $pPrice,
            'common_service' => $cService,
        ]);
    }

    /* ===============================
     | UPDATE LOCK STATUS PASIEN
     =============================== */
    private function updateLockStatus(string $regNo, string $status): void
    {
        if (empty($regNo)) {
            return;
        }
        DB::table('rsmst_pasiens')
            ->where('reg_no', $regNo)
            ->update(['lockstatus' => $status]);
    }

    /* ---- LOV Room Listener ---- */
    #[On('lov.selected.riFormRoom')]
    public function riFormRoom(string $target, ?array $payload): void
    {
        if (empty($payload)) {
            // User klik "Ubah" / clear
            $this->formDaftar['roomId'] = '';
            $this->formDaftar['roomDesc'] = '';
            $this->formDaftar['bedNo'] = '';
            $this->formDaftar['bangsalId'] = '';
            $this->formDaftar['bangsalDesc'] = '';
            $this->bangsalId = '';
            $this->incrementVersion('bangsal');
            return;
        }

        $roomId = $payload['room_id'] ?? '';
        $roomName = $payload['room_name'] ?? '';
        $bedNo = $payload['bed_no'] ?? '';

        // Lookup bangsal_id dari rsmst_rooms karena lov-room tidak mengirim bangsal
        $bangsalRow = DB::table('rsmst_rooms as r')->join('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')->where('r.room_id', $roomId)->select('r.bangsal_id', 'b.bangsal_name')->first();

        $this->formDaftar['roomId'] = $roomId;
        $this->formDaftar['roomDesc'] = $roomName;
        $this->formDaftar['bedNo'] = $bedNo;
        $this->formDaftar['bangsalId'] = $bangsalRow->bangsal_id ?? '';
        $this->formDaftar['bangsalDesc'] = $bangsalRow->bangsal_name ?? '';
        $this->bangsalId = $bangsalRow->bangsal_id ?? '';

        $this->incrementVersion('bangsal');
    }

    /* ---- LOV Listeners ---- */
    #[On('lov.selected.riFormPasien')]
    public function riFormPasien(string $target, array $payload): void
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
        $this->dispatch('focus-cari-dokter-ri');
    }

    #[On('lov.selected.riFormDokter')]
    public function riFormDokter(string $target, array $payload): void
    {
        $this->formDaftar['drId'] = $payload['dr_id'] ?? '';
        $this->formDaftar['drDesc'] = $payload['dr_name'] ?? '';
        $this->formDaftar['kddrbpjs'] = $payload['kd_dr_bpjs'] ?? '';
        $this->formDaftar['kdpolibpjs'] = $payload['kd_poli_bpjs'] ?? '';
        $this->formDaftar['poliId'] = $payload['poli_id'] ?? '';
        $this->formDaftar['poliDesc'] = $payload['poli_desc'] ?? '';
        $this->incrementVersion('dokter');
        $this->incrementVersion('modal');
    }

    /* ---- SEP & SPRI event dari vclaim-ri-actions ---- */
    #[On('sep-generated-ri')]
    public function handleSepGenerated(array $reqSep, string $noSep = '', array $resSep = []): void
    {
        Gate::authorize($this->formMode === 'create' ? 'ri.daftar.tambah' : 'ri.daftar.ubah');

        $this->formDaftar['sep']['reqSep'] = $reqSep;

        if (!empty($noSep)) {
            $this->formDaftar['sep']['noSep'] = $noSep;
            $this->formDaftar['sep']['resSep'] = $resSep;
        }

        $noRujukan = $reqSep['request']['t_sep']['rujukan']['noRujukan'] ?? null;
        if ($noRujukan) {
            $this->formDaftar['noReferensi'] = $noRujukan;
        }

        // Simpan ke JSON agar noSep tidak hilang saat reload
        if ($this->riHdrNo) {
            $this->updateJsonData($this->riHdrNo);
        }

        $this->incrementVersion('modal');
    }

    /**
     * FIX: Handler spri-generated-ri yang sebelumnya MISSING.
     * Dipanggil dari vclaim-ri-actions saat SPRI berhasil disimpan ke BPJS.
     * Menyimpan spriData ke dataDaftarRi agar tersimpan ke JSON.
     */
    #[On('spri-generated-ri')]
    public function handleSpriGenerated(array $spriData): void
    {
        Gate::authorize($this->formMode === 'create' ? 'ri.daftar.tambah' : 'ri.daftar.ubah');

        $this->formDaftar['spri'] = $spriData;

        // Sync noReferensi dari noSPRIBPJS jika belum ada rujukan lain
        if (!empty($spriData['noSPRIBPJS']) && empty($this->formDaftar['noReferensi'])) {
            $this->formDaftar['noReferensi'] = $spriData['noSPRIBPJS'];
        }

        // Simpan ke JSON agar SPRI tidak hilang saat modal ditutup/dibuka ulang
        if ($this->riHdrNo) {
            $this->updateJsonData($this->riHdrNo);
        }

        $this->incrementVersion('modal');
    }

    /* ---- Vclaim ---- */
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
        $this->dispatch('open-vclaim-modal-ri', riHdrNo: $this->riHdrNo, regNo: $this->formDaftar['regNo'], drId: $this->formDaftar['drId'], drDesc: $this->formDaftar['drDesc'], poliId: $this->formDaftar['poliId'] ?? null, poliDesc: $this->formDaftar['poliDesc'] ?? null, kdpolibpjs: $this->formDaftar['kdpolibpjs'] ?? null, noReferensi: $this->formDaftar['noReferensi'] ?? null, sepData: $this->formDaftar['sep'] ?? [], spriData: $this->formDaftar['spri'] ?? []);
    }

    public function cetakSEP(): void
    {
        if (empty($this->formDaftar['sep']['noSep'])) {
            $this->dispatch('toast', type: 'error', message: 'Tidak ada SEP untuk dicetak.');
            return;
        }
        $this->dispatch('cetak-sep-ri.open', riHdrNo: $this->riHdrNo);
    }

    /* ---- Updated Hooks ---- */
    public function updated(string $name, mixed $value): void
    {
        if ($name === 'klaimId') {
            $this->klaimId = $value;
            $this->formDaftar['klaimId'] = $value;
            $this->formDaftar['klaimStatus'] = DB::table('rsmst_klaimtypes')->where('klaim_id', $value)->value('klaim_status') ?? 'UMUM';
            $this->incrementVersion('modal');
        }

        // Toggle Admin Usia: ON → ambil nilai dari rsmst_parameters par_id=3
        //                    OFF → set 0
        if ($name === 'statusAdminAge') {
            if ($this->statusAdminAge) {
                $parValue = DB::table('rsmst_parameters')->where('par_id', 3)->value('par_value');
                $this->formDaftar['adminAge'] = (int) ($parValue ?? 0);
            } else {
                $this->formDaftar['adminAge'] = 0;
            }
            $this->incrementVersion('modal');
        }

        if ($name === 'kasusPolisi') {
            $this->formDaftar['kasusPolisi'] = $this->kasusPolisi ? '1' : '0';
            $this->incrementVersion('modal');
        }
    }

    /* ---- Helpers ---- */
    protected function resetForm(): void
    {
        $this->modalTerbuka = false;
        $this->reset(['riHdrNo', 'formDaftar', 'dataPasien', 'rujukanMasuk']);
        $this->resetVersion();
        $this->klaimId = 'UM';
        $this->entryId = '1';
        $this->bangsalId = '';
        $this->statusAdminAge = false;
        $this->kasusPolisi = false;
        $this->formMode = 'create';
        $this->isFormLocked = false;
    }

    private function syncFromDataDaftarRI(): void
    {
        $this->riHdrNo = isset($this->formDaftar['riHdrNo']) ? (string) $this->formDaftar['riHdrNo'] : null;
        $this->klaimId = $this->formDaftar['klaimId'] ?? 'UM';
        $this->entryId = $this->formDaftar['entryId'] ?? '1';
        $this->bangsalId = $this->formDaftar['bangsalId'] ?? '';
        $this->statusAdminAge = ($this->formDaftar['statusAdminAge'] ?? '0') === '1';
        $this->kasusPolisi = ($this->formDaftar['kasusPolisi'] ?? '0') === '1';
    }

    /* ===============================
     | iDRG (E-Klaim Kemenkes)
     =============================== */
    // Modal iDRG/INACBG full pindah ke SFC idrg-ri-actions (sibling component
    // di-embed di ⚡daftar-ri.blade.php). Trigger lewat dispatch event
    // 'daftar-ri.idrg.open'.
};
?>

{{-- NOTE: Blade template (HTML) sama persis dengan file asli.
     Copy paste blade dari file asli ke setelah baris ini.
     Hanya PHP class di atas yang berubah (tambahan handler spri-generated-ri). --}}

<div>
    <x-modal name="ri-actions" size="full" height="full" focusable>
        {{-- Isi modal (LOV pasien/dokter/ruang, VClaim) hanya di-mount saat modal terbuka:
             tertutup = nol komponen, tutup = dihapus. Guard pakai flag $modalTerbuka karena
             mode create belum punya riHdrNo. --}}
        @if ($modalTerbuka)
        <x-dirty-modal-content
            name="ri-actions"
            event="refresh-after-ri.saved"
            label="Rawat Inap"
            :wireKey="$this->renderKey('modal', [$formMode, $riHdrNo ?? 'new'])">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data Rawat Inap' : 'Tambah Data Rawat Inap'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="RI" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                <x-slot:badge>
                    <x-badge
                        :variant="$formMode === 'edit' ? 'warning' : 'success'">{{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- STICKY DISPLAY PASIEN --}}
            @if (!empty($dataPasien['pasien']['regNo']))
                <div id="DataPasien"
                    class="sticky top-0 z-20 px-4 py-2 bg-canvas border-b border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0"
                    wire:key="{{ $this->renderKey('pasien', [$dataPasien['pasien']['regNo'] ?? '']) }}">
                    @php
                        $klaimId = $formDaftar['klaimId'] ?? '-';
                        $klaimRow = DB::table('rsmst_klaimtypes')
                            ->where('klaim_id', $klaimId)
                            ->select('klaim_status', 'klaim_desc')
                            ->first();
                        $klaimDesc = $klaimRow->klaim_desc ?? 'Asuransi Lain';
                        $badgeVariant = match ($klaimId) {
                            'UM' => 'success',
                            'JM' => 'brand',
                            'KR' => 'warning',
                            default => 'danger',
                        };
                    @endphp
                    <div class="grid grid-cols-3 gap-3 pl-3 py-1 bg-surface-soft dark:bg-gray-800 rounded-lg">
                        <div class="min-w-0">
                            <div class="text-base font-semibold text-body dark:text-gray-300">
                                {{ $dataPasien['pasien']['regNo'] }}</div>
                            <div class="text-2xl font-semibold text-primary dark:text-white truncate">
                                {{ strtoupper($dataPasien['pasien']['regName'] ?? '-') }}
                                / ({{ $dataPasien['pasien']['jenisKelamin']['jenisKelaminDesc'] ?? '-' }})
                                / {{ $dataPasien['pasien']['thn'] ?? '-' }} Thn
                            </div>
                            <div class="font-normal text-sm text-body dark:text-gray-400 truncate">
                                {{ $dataPasien['pasien']['identitas']['alamat'] ?? '-' }}</div>
                        </div>
                        <div class="text-sm">
                            {{-- DPJP = Leveling Dokter (drName + levelDokter), Penerima = drDesc — pola kolom DPJP Daftar RI --}}
                            @if (!empty($formDaftar['pengkajianAwalPasienRawatInap']['levelingDokter']))
                                <div class="text-xs text-muted dark:text-gray-400">DPJP:</div>
                                @foreach ($formDaftar['pengkajianAwalPasienRawatInap']['levelingDokter'] as $dokterLeveling)
                                    @if (!empty($dokterLeveling['drName']))
                                        <div class="font-semibold text-ink dark:text-gray-200">
                                            {{ $dokterLeveling['drName'] }}
                                            @if (!empty($dokterLeveling['levelDokter']))
                                                <span class="text-xs font-normal text-muted-soft">({{ $dokterLeveling['levelDokter'] === 'RawatGabung' ? 'Rawat Gabung' : $dokterLeveling['levelDokter'] }})</span>
                                            @endif
                                        </div>
                                    @endif
                                @endforeach
                            @else
                                <div class="text-xs text-muted dark:text-gray-400">DPJP:</div>
                                <div class="text-xs text-muted-soft">—</div>
                            @endif
                            <div class="mt-1 text-xs italic text-muted dark:text-gray-400">Penerima: {{ $formDaftar['drDesc'] ?? '-' }}</div>
                        </div>
                        <div class="px-2 text-sm text-ink dark:text-gray-100">
                            <p class="text-right text-muted dark:text-gray-400">
                                {{ $formDaftar['bangsalDesc'] ?? '-' }}</p>
                            <p class="font-semibold text-right">
                                {{ $formDaftar['roomDesc'] ?? '-' }}
                                &nbsp;<x-badge :variant="$badgeVariant">{{ $klaimDesc }}</x-badge>
                            </p>
                            <p class="text-right text-xs text-muted dark:text-gray-400">Tgl Masuk:
                                {{ $formDaftar['entryDate'] ?? '-' }}</p>
                        </div>
                    </div>
                </div>
            @endif

            {{-- BODY --}}
            <div class="flex-1 overflow-y-auto px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20" x-data
                x-on:focus-cari-pasien-ri.window="$nextTick(() => setTimeout(() => $refs.lovPasienRi?.querySelector('input')?.focus(), 150))"
                x-on:focus-cari-dokter-ri.window="$nextTick(() => setTimeout(() => $refs.lovDokterRi?.querySelector('input')?.focus(), 150))">

                {{-- ASAL RUJUKAN — sama dengan Pendaftaran UGD: petugas perlu tahu kenapa
                     sebagian isian sudah terisi, dan pasien mana yang harus dicari. --}}
                @if ($rujukanMasuk !== [])
                    <div
                        class="mb-4 px-4 py-3 border rounded-2xl bg-blue-50 border-blue-200 dark:bg-blue-900/20 dark:border-blue-800">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="text-sm font-semibold text-info-deep dark:text-blue-200">
                                Pendaftaran dari rujukan masuk rawat inap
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
                                akan disimpan ke pasien yang Anda pilih.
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

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">

                    {{-- KOLOM 1: Pasien & Dokter --}}
                    <div
                        class="p-6 space-y-5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-muted dark:text-gray-400">Data
                            Pasien & Dokter</h3>

                        <div>
                            <x-toggle wire:model.live="formDaftar.passStatus" trueValue="N" falseValue="O"
                                label="Pasien Baru" :disabled="$isFormLocked" />
                            <p class="mt-1 text-xs text-muted-soft">Tidak dicentang = Pasien Lama.</p>
                        </div>

                        <div x-ref="lovPasienRi"
                            x-on:keydown.enter.prevent="$nextTick(() => $refs.lovDokterRi?.querySelector('input')?.focus())">
                            <livewire:lov.pasien.lov-pasien target="riFormPasien" :initialRegNo="$formDaftar['regNo'] ?? ''" :disabled="$isFormLocked || $formMode === 'edit'" />
                            <x-input-error :messages="$errors->get('formDaftar.regNo')" class="mt-1" />
                        </div>

                        <div x-ref="lovDokterRi">
                            <livewire:lov.dokter.lov-dokter label="Cari Dokter DPJP RI" target="riFormDokter"
                                :initialDrId="$formDaftar['drId'] ?? null" :disabled="$isFormLocked" />
                            <x-input-error :messages="$errors->get('formDaftar.drId')" class="mt-1" />
                        </div>

                        @if (!empty($formDaftar['kddrbpjs']))
                            <div
                                class="px-3 py-2 text-xs border border-hairline rounded-lg bg-surface-soft dark:bg-gray-800 dark:border-gray-700">
                                <span class="font-semibold">Kode Dr BPJS:</span> {{ $formDaftar['kddrbpjs'] }}
                                &nbsp;|&nbsp;
                                <span class="font-semibold">Poli:</span> {{ $formDaftar['poliDesc'] ?? '-' }}
                                ({{ $formDaftar['kdpolibpjs'] ?? '-' }})
                            </div>
                        @endif
                    </div>

                    {{-- KOLOM 2: Kamar / Bangsal + Toggle --}}
                    <div class="p-6 space-y-5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700"
                        wire:key="{{ $this->renderKey('bangsal', [$bangsalId, $formDaftar['roomId'] ?? '']) }}">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-muted dark:text-gray-400">Kamar
                            & Bangsal</h3>

                        {{-- LOV Room menggantikan 3 select manual (bangsal → ruang → bed).
                             Query sudah exclude kamar yang terisi (rsview_roominapes).
                             Listener: lov.selected.riFormRoom → riFormRoom() --}}
                        <div>
                            <livewire:lov.room.lov-room target="riFormRoom" label="Cari Ruangan / Bed *"
                                :initialRoomId="$formDaftar['roomId'] ?? null" :disabled="$isFormLocked" />
                            <x-input-error :messages="$errors->get('formDaftar.roomId')" class="mt-1" />
                            <x-input-error :messages="$errors->get('formDaftar.bedNo')" class="mt-1" />
                            <x-input-error :messages="$errors->get('formDaftar.bangsalId')" class="mt-1" />
                        </div>

                        {{-- Bangsal otomatis dari pilihan LOV Room --}}
                        @if (!empty($formDaftar['bangsalDesc']))
                            <div
                                class="px-3 py-2 text-xs border border-hairline rounded-lg bg-surface-soft dark:bg-gray-800 dark:border-gray-700">
                                <span class="text-muted">Bangsal:</span>
                                <span class="ml-1 font-semibold">{{ $formDaftar['bangsalDesc'] }}</span>
                                <span class="ml-2 text-muted-soft">({{ $formDaftar['bangsalId'] ?? '-' }})</span>
                            </div>
                        @endif

                        <div>
                            <x-input-label value="Status RI" />
                            <x-select-input wire:model.live="formDaftar.riStatus" class="w-full mt-1"
                                :disabled="$isFormLocked">
                                {{-- Kode = rstxn_rihdrs.ri_status yang dipakai daftar & kasir RI --}}
                                <option value="I">Dirawat</option>
                                <option value="P">Pulang</option>
                                <option value="F">Batal</option>
                            </x-select-input>
                            <x-input-error :messages="$errors->get('formDaftar.riStatus')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label value="Cara Masuk" />
                            <div class="grid grid-cols-2 gap-2 mt-2">
                                @foreach ($entryOptions as $entry)
                                    <x-radio-button :label="$entry['entryDesc']" :value="$entry['entryId']" name="entryId"
                                        wire:model.live="entryId" :disabled="$isFormLocked" />
                                @endforeach
                            </div>
                        </div>

                        {{-- Toggle: Admin Usia (par_id=3 dari rsmst_parameters) --}}
                        <div class="p-3 border rounded-lg bg-surface-soft dark:bg-gray-800 dark:border-gray-700 space-y-2">
                            {{-- :trueValue/:falseValue WAJIB utk properti bool — default komponen 'Y'/'N'
                                 bikin toggle nyangkut ON: $set(...,'N') → string tak kosong →
                                 dicast bool = true, jadi tak bisa dimatikan lagi. --}}
                            <x-toggle wire:model.live="statusAdminAge" :trueValue="true" :falseValue="false"
                                label="Kenakan Biaya Admin Usia (14+)" :disabled="$isFormLocked" />
                            @if ($statusAdminAge)
                                <div class="flex items-center gap-2">
                                    <span class="text-xs text-muted">Nominal:</span>
                                    <span class="text-sm font-semibold text-blue-600 dark:text-blue-400">
                                        Rp {{ number_format($formDaftar['adminAge'] ?? 0, 0, ',', '.') }}
                                    </span>
                                    <span class="text-xs text-muted-soft">(parameter par_id = 3)</span>
                                </div>
                            @else
                                <p class="text-xs text-muted-soft">Tidak dikenakan biaya admin usia.</p>
                            @endif
                        </div>

                        {{-- Toggle: Kasus Polisi / Medikolegal --}}
                        <div class="p-3 border rounded-lg bg-surface-soft dark:bg-gray-800 dark:border-gray-700">
                            <x-toggle wire:model.live="kasusPolisi" :trueValue="true" :falseValue="false"
                                label="Kasus Polisi / Medikolegal"
                                :disabled="$isFormLocked" />
                            @if ($kasusPolisi)
                                <p class="mt-1 text-xs text-amber-600 dark:text-amber-400 font-medium">
                                    ⚠ Kasus ini melibatkan kepolisian / medikolegal.
                                </p>
                            @endif
                        </div>

                    </div>

                    {{-- KOLOM 3: Klaim & BPJS --}}
                    <div
                        class="p-6 space-y-5 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-muted dark:text-gray-400">
                            Klaim & BPJS</h3>

                        <div>
                            <x-input-label value="Jenis Klaim" />
                            <div class="grid grid-cols-3 gap-2 mt-2">
                                @foreach ($klaimOptions as $klaim)
                                    <x-radio-button :label="$klaim['klaimDesc']" :value="(string) $klaim['klaimId']" name="klaimId"
                                        wire:model.live="klaimId" :disabled="$isFormLocked" />
                                @endforeach
                            </div>
                            <x-input-error :messages="$errors->get('formDaftar.klaimId')" class="mt-1" />
                        </div>

                        @if (($formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($formDaftar['klaimId'] ?? '') === 'JM')
                            <div>
                                <x-input-label value="No Referensi / Rujukan" />
                                <x-text-input wire:model.live="formDaftar.noReferensi" class="block w-full mt-1"
                                    :disabled="$isFormLocked" placeholder="No. Rujukan dari FKTP" />
                                <p class="mt-1 text-xs text-muted-soft">Isi nomor rujukan dari Faskes Tingkat Pertama
                                    (FKTP).</p>
                                <x-input-error :messages="$errors->get('formDaftar.noReferensi')" class="mt-1" />
                            </div>

                            <div class="space-y-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    {{-- Tombol SPRI / SEP: hanya mode edit + klaim BPJS --}}
                                    @if ($formMode === 'edit' && (($formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($formDaftar['klaimId'] ?? '') === 'JM'))
                                        <x-info-button type="button" wire:click="openVclaimModal"
                                            class="gap-2 text-xs">
                                            <x-ikon nama="dokumen" />
                                            SPRI / SEP
                                        </x-info-button>
                                    @endif

                                    @if (!empty($formDaftar['sep']['noSep']))
                                        <x-cetak-button wire:click="cetakSEP" title="Cetak SEP" />
                                        <div
                                            class="flex items-center gap-1 px-2 py-1 text-xs text-green-700 bg-green-100 rounded-full dark:bg-green-900/30 dark:text-green-300">
                                            <svg class="w-3 h-3" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            SEP: {{ $formDaftar['sep']['noSep'] }}
                                        </div>
                                    @endif
                                </div>

                                @if (!empty($formDaftar['sep']['noSep']))
                                    <div
                                        class="flex items-center gap-2 px-3 py-2 text-sm border border-blue-200 rounded-lg bg-blue-50 dark:bg-blue-900/20 dark:border-blue-800">
                                        <div class="flex-1">
                                            <span class="text-xs font-medium text-blue-700 dark:text-blue-300">SEP
                                                RI:</span>
                                            <span
                                                class="ml-2 font-mono text-sm font-semibold text-blue-800 dark:text-blue-200">{{ $formDaftar['sep']['noSep'] }}</span>
                                        </div>
                                        <span class="text-xs text-blue-500">
                                            {{ Carbon::parse($formDaftar['sep']['resSep']['tglSEP'] ?? now())->format('d/m/Y') }}
                                        </span>
                                    </div>
                                @endif

                                @if (!empty($formDaftar['spri']['noSPRIBPJS']))
                                    <div
                                        class="flex items-center gap-2 px-3 py-2 text-sm border border-purple-200 rounded-lg bg-purple-50 dark:bg-purple-900/20 dark:border-purple-800">
                                        <span class="text-xs font-medium text-purple-700 dark:text-purple-300">SPRI
                                            BPJS:</span>
                                        <span
                                            class="ml-1 font-mono text-sm font-semibold text-purple-800 dark:text-purple-200">{{ $formDaftar['spri']['noSPRIBPJS'] }}</span>
                                    </div>
                                @endif

                                <livewire:pages::transaksi.ri.daftar-ri.vclaim-ri-actions :riHdrNo="$riHdrNo ?? null"
                                    wire:key="vclaim-ri-actions-{{ $riHdrNo ?? 'new' }}" />

                                <div>
                                    <x-input-label value="No SEP (manual)" />
                                    <x-text-input wire:model.live="formDaftar.sep.noSep" class="block w-full mt-1"
                                        :disabled="$isFormLocked" />
                                </div>
                            </div>
                        @endif
                    </div>

                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0">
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
                        <x-secondary-button x-on:click="tryClose()"><x-ikon nama="batal" /> Batal</x-secondary-button>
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
    <livewire:pages::components.modul-dokumen.bpjs.cetak-sep.cetak-sep wire:key="cetak-sep-ri" />

    {{-- iDRG (E-Klaim) Modal --}}
</div>

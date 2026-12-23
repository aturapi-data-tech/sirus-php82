<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use App\Http\Traits\BPJS\AntrianTrait;
use Carbon\Carbon;
use App\Http\Traits\BPJS\VclaimTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\LogPerubahan;
use App\Support\NomorPelayanan;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\OracleLob;

new class extends Component {
    // CATATAN: VclaimTrait & AntrianTrait TIDAK di-use di sini karena keduanya
    // mendefinisikan method yang sama (sendResponse, sendError, signature, dll).
    // Jika dipakai bersamaan dalam satu class → PHP fatal error "conflict".
    // Solusi: gunakan static call langsung VclaimTrait::method() & AntrianTrait::method()
    // — PHP mengizinkan static call ke trait tanpa harus use-nya di class.
    use EmrRJTrait, MasterPasienTrait, WithRenderVersioningTrait;

    #[Locked] // klien tak bisa membalik mode untuk lolos cek Ubah
    public string $formMode = 'create';
    // true hanya selama modal terbuka — guard @if isi modal. Tidak bisa pakai $rjNo karena
    // mode create memang tanpa rjNo; isi modal (LOV pasien/dokter, vclaim) baru di-mount saat dibuka.
    public bool $modalTerbuka = false;
    public bool $isFormLocked = false;

    public ?string $rjNo = null;
    public ?string $kronisNotice = null;
    /**
     * MODEL FORM pendaftaran — bukan dokumen EMR.
     *
     * Saat `create` isinya memang cuma template header (getDefaultRJTemplate). Saat `edit`
     * dulu diisi dokumen `datadaftarpolirj_json` UTUH, padahal updateJsonData() hanya
     * menyalin balik $allowedFields; sisanya (anamnesa, pemeriksaan, cppt, modul dokumen …)
     * cuma menumpang di snapshot Livewire dan dikirim bolak-balik tiap ketikan.
     * Kini muatan edit disaring ke KUNCI_FORM.
     */
    public array $formDaftar = ['passStatus' => 'O'];

    /**
     * Kunci yang boleh tinggal di model form = union dari:
     * (a) $allowedFields di updateJsonData(), (b) kunci getDefaultRJTemplate(),
     * (c) tiga kunci yang hanya DIBACA untuk tampilan (poliPrice, rjAdmin, rsAdmin).
     * Menyimpan di luar daftar ini berarti menyeret EMR ke dalam form pendaftaran.
     */
    private const KUNCI_FORM = [
        'regNo', 'regName', 'drId', 'drDesc', 'poliId', 'poliDesc', 'klaimId', 'klaimStatus',
        'kunjunganId', 'rjDate', 'rjNo', 'shift', 'noAntrian', 'noBooking', 'slCodeFrom',
        'passStatus', 'rjStatus', 'txnStatus', 'ermStatus', 'cekLab', 'kunjunganInternalStatus',
        'noReferensi', 'postInap', 'internal12', 'internal12Desc', 'internal12Options',
        'kontrol12', 'kontrol12Desc', 'kontrol12Options', 'taskIdPelayanan', 'tambahPendaftaran',
        'taskId1', 'taskId1Status', 'taskId2', 'taskId2Status', 'taskId3', 'taskId3Status',
        'kddrbpjs', 'kdpolibpjs', 'sep', 'poliPrice', 'rjAdmin', 'rsAdmin',
    ];
    public array $dataPasien = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal', 'pasien', 'dokter'];

    public string $klaimId = 'UM';
    public array $klaimOptions = [['klaimId' => 'UM', 'klaimDesc' => 'UMUM'], ['klaimId' => 'JM', 'klaimDesc' => 'BPJS'], ['klaimId' => 'JR', 'klaimDesc' => 'JASA RAHARJA'], ['klaimId' => 'JML', 'klaimDesc' => 'Asuransi Lain'], ['klaimId' => 'KR', 'klaimDesc' => 'Kronis']];

    public string $kunjunganId = '1';
    public array $kunjunganOptions = [['kunjunganId' => '1', 'kunjunganDesc' => 'Rujukan FKTP'], ['kunjunganId' => '2', 'kunjunganDesc' => 'Rujukan Internal'], ['kunjunganId' => '3', 'kunjunganDesc' => 'Kontrol'], ['kunjunganId' => '4', 'kunjunganDesc' => 'Rujukan Antar RS']];

    public string $kontrol12 = '1';
    public array $kontrol12Options = [['kontrol12' => '1', 'kontrol12Desc' => 'Faskes Tingkat 1'], ['kontrol12' => '2', 'kontrol12Desc' => 'Faskes Tingkat 2 RS']];

    public string $internal12 = '1';
    public array $internal12Options = [['internal12' => '1', 'internal12Desc' => 'Faskes Tingkat 1'], ['internal12' => '2', 'internal12Desc' => 'Faskes Tingkat 2 RS']];

    /* ===============================
     | MOUNT
     =============================== */
    /** Snapshot reqSep seperti tersimpan di DB — pembanding "isi SEP berubah" sebelum Update SEP. */
    public array $reqSepTersimpan = [];

    public function mount(): void
    {
        $this->registerAreas(['modal', 'pasien', 'dokter', 'satu-sehat']);
    }

    /* ===============================
     | OPEN CREATE
     =============================== */
    #[On('daftar-rj.create.open')]
    #[Authorize('rj.daftar.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->formMode = 'create';
        $this->resetValidation();

        $this->formDaftar = $this->getDefaultRJTemplate();
        $this->reqSepTersimpan = [];

        $now = Carbon::now();
        $this->formDaftar['rjDate'] = $now->format('d/m/Y H:i:s');
        $this->formDaftar['shift'] = $this->resolveShiftByTime($now->format('H:i:s'));

        $this->modalTerbuka = true;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'rj-actions');
        $this->dispatch('focus-cari-pasien');
    }

    /* ===============================
     | OPEN EDIT
     =============================== */
    #[On('daftar-rj.edit.open')]
    #[Authorize('rj.daftar.ubah')]
    public function openEdit(string $rjNo): void
    {
        $this->resetForm();
        $this->rjNo = $rjNo;
        $this->formMode = 'edit';
        $this->resetValidation();

        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        if ($this->checkRJStatus($rjNo)) {
            $this->isFormLocked = true;
            $this->dispatch('toast', type: 'warning', message: 'Data Rawat Jalan ini sudah selesai dan tidak bisa diubah.');
        }

        // Hanya kunci milik form yang ditahan — cabang EMR tidak ikut ke snapshot.
        $this->formDaftar = array_intersect_key($data, array_flip(self::KUNCI_FORM));
        $this->reqSepTersimpan = $data['sep']['reqSep'] ?? [];
        $this->dataPasien = $this->findDataMasterPasien($this->formDaftar['regNo'] ?? '');
        $this->syncFromDataDaftarPoliRJ();

        $this->modalTerbuka = true;
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'rj-actions');

        if (empty($this->formDaftar['regNo'])) {
            $this->dispatch('focus-cari-pasien');
        }
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'rj-actions');
    }

    /* ===============================
     | SAVE
     =============================== */
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'rj.daftar.tambah' : 'rj.daftar.ubah');

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menyimpan data.');
            return;
        }

        $this->setDataPrimer();
        $this->validateDataRJ();

        $rjNo = $this->formDaftar['rjNo'] ?? null;

        if (!$rjNo) {
            $this->dispatch('toast', type: 'error', message: 'Nomor RJ tidak valid.');
            return;
        }

        try {
            // ============================================================
            // 0. GUARD ANTI-DUPLIKAT (cek dini) — double submit / dua tab
            //    membuat pasien yang sama terdaftar 2x dengan kode booking
            //    beda sepersekian detik. Cek dini di sini mencegah push
            //    antrean/SEP BPJS ganda; cek OTORITATIF diulang di dalam
            //    Cache::lock sebelum insert (menutup race antar request).
            // ============================================================
            if ($this->formMode === 'create') {
                $rjNoDuplikat = $this->cekDuplikatPendaftaran();
                if ($rjNoDuplikat) {
                    $this->dispatch('toast', type: 'error', message: "Pasien sudah terdaftar di dokter yang sama hari ini (No. RJ {$rjNoDuplikat}). Pendaftaran ganda dibatalkan.", title: 'Pendaftaran Ganda', position: 'top-end', duration: 8000);
                    return;
                }
            }

            // ============================================================
            // 1. QUERY isPoliSpesialis SEKALI — dipakai di step 2 & 3
            // ============================================================
            $isPoliSpesialis = DB::table('rsmst_polis')->where('poli_id', $this->formDaftar['poliId'])->where('spesialis_status', '1')->exists();

            // ============================================================
            // 1b. CEK KUOTA — hanya untuk poli spesialis, warning saja
            // ============================================================
            if ($isPoliSpesialis && $this->formMode === 'create') {
                $jadwal = $this->getJadwalPraktek(Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['rjDate']));

                if ($jadwal['_not_found'] ?? false) {
                    $this->dispatch('toast', type: 'warning', message: 'Jadwal praktek dokter tidak ditemukan untuk hari ini. Data tetap disimpan.', title: 'Jadwal Tidak Ditemukan', position: 'top-end', duration: 7000);
                } else {
                    $rjDateCarbon = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['rjDate']);

                    $jumlahRjhdrs = DB::table('rstxn_rjhdrs')
                        ->where('dr_id', $this->formDaftar['drId'])
                        ->where('poli_id', $this->formDaftar['poliId'])
                        ->where('klaim_id', '!=', 'KR')
                        ->whereRaw("to_char(rj_date,'ddmmyyyy') = ?", [$rjDateCarbon->format('dmY')])
                        ->count();

                    $jumlahBooking = DB::table('referensi_mobilejkn_bpjs as b')->join('rsmst_doctors as d', 'd.kd_dr_bpjs', '=', 'b.kodedokter')->where('d.dr_id', $this->formDaftar['drId'])->where('b.tanggalperiksa', $rjDateCarbon->format('Y-m-d'))->where('b.status', 'Belum')->count();

                    $jumlahTerdaftar = $jumlahRjhdrs + $jumlahBooking;

                    if ($jumlahTerdaftar >= $jadwal['kuota']) {
                        $this->dispatch('toast', type: 'warning', message: "Kuota praktek penuh! (Kuota: {$jadwal['kuota']}, Terdaftar: {$jumlahTerdaftar}). Data tetap disimpan.", title: 'Kuota Penuh', position: 'top-end', duration: 7000);
                    }
                }
            }

            // ============================================================
            // 2. BPJS ANTRIAN — hanya untuk poli spesialis, bukan KR
            // ============================================================
            if ($this->formDaftar['klaimId'] !== 'KR' && $isPoliSpesialis) {
                $this->pushDataAntrian($isPoliSpesialis);
            }

            // ============================================================
            // 3. DB TRANSACTION — SENGAJA SEBELUM SEP.
            //    Dulu SEP dibuat dulu baru simpan DB: bila simpan gagal
            //    (duplikat/ORA-00001/lock timeout), SEP sudah tercipta di BPJS
            //    tapi tak tercatat di vno_sep & JSON (SEP yatim). Kini row RJ
            //    dipastikan ada dulu, SEP menyusul lalu langsung di-persist.
            // ============================================================
            $message = '';

            if ($this->formMode === 'create') {
                $drId = $this->formDaftar['drId'];
                $rjDateCarbon = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['rjDate']);

                // Global lock + retry: cegah rj_no kembar antar request (PK RS.RR1_PK)
                // dan toleransi race lintas-sistem (legacy Oracle Dev 6i bypass app-lock).
                $maxAttempts = 5;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    try {
                        Cache::lock('lock:rjno-seq', 15)->block(5, function () use ($drId, $rjDateCarbon, &$message, &$rjNo) {
                            DB::transaction(function () use ($drId, $rjDateCarbon, &$message, &$rjNo) {
                                // Guard otoritatif: request kembar yang lolos cek dini
                                // (masuk hampir bersamaan) tertahan lock ini — yang
                                // menang insert duluan, yang kalah terdeteksi di sini.
                                $rjNoDuplikat = $this->cekDuplikatPendaftaran();
                                if ($rjNoDuplikat) {
                                    throw new \RuntimeException("Pasien sudah terdaftar di dokter yang sama hari ini (No. RJ {$rjNoDuplikat}). Pendaftaran ganda dibatalkan.");
                                }

                                if (!empty($this->formDaftar['klaimId']) && $this->formDaftar['klaimId'] !== 'KR') {
                                    $this->formDaftar['noAntrian'] = $this->hitungNoAntrian($drId, $rjDateCarbon);
                                }
                                $rjNo = (string) ((int) DB::table('rstxn_rjhdrs')->max('rj_no') + 1);
                                $this->formDaftar['rjNo'] = $rjNo;
                                DB::table('rstxn_rjhdrs')->insert($this->buildPayload($rjNo));
                                $this->updateJsonData($rjNo);
                                $message = 'Data Rawat Jalan berhasil disimpan.';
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
            } else {
                DB::transaction(function () use ($rjNo, &$message) {
                    $this->lockRJRow($rjNo);
                    // Layar lain bisa lebih dulu mengisi nomor sejak form ini dibaca — pakai yang tersimpan.
                    $this->formDaftar['noBooking'] = NomorPelayanan::ambilNomorYangSudahAda(NomorPelayanan::LAYANAN_RJ, $rjNo) ?? $this->formDaftar['noBooking'];
                    DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->update($this->buildPayload($rjNo));
                    $this->updateJsonData($rjNo);
                    $message = 'Data Rawat Jalan berhasil diperbarui.';
                });
            }

            // ============================================================
            // 4. BPJS SEP — setelah row RJ tersimpan; sukses insert/update
            //    langsung di-persist sendiri (persistSepNode) sehingga SEP
            //    tidak pernah yatim walau ada kegagalan lain setelahnya.
            // ============================================================
            $isBpjs = ($this->formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($this->formDaftar['klaimId'] ?? '') === 'JM';

            if ($isBpjs) {
                $statusTambahPendaftaran = $this->formDaftar['taskIdPelayanan']['tambahPendaftaran'] ?? '';
                $statusTaskId3 = $this->formDaftar['taskIdPelayanan']['taskId3Status'] ?? '';
                $antrianSudahOk = $statusTambahPendaftaran == 200 || $statusTambahPendaftaran == 208 || $statusTaskId3 == 200 || $statusTaskId3 == 208;

                // SEP diblok HANYA jika poli spesialis DAN antrian belum berhasil
                if ($isPoliSpesialis && !$antrianSudahOk) {
                    $this->dispatch('toast', type: 'warning', message: 'Harap selesaikan tambah antrian BPJS terlebih dahulu sebelum membuat SEP.', title: 'Antrian Belum Terdaftar', position: 'top-right', duration: 6000);
                    // Data RJ sudah tersimpan; SEP bisa dibuat ulang dari modal
                } else {
                    $this->handleSepCreation();
                }
            }

            // ============================================================
            // 5. AFTER SAVE
            // ============================================================
            $this->afterSave($message);
        } catch (LockTimeoutException $e) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sedang sibuk, silakan coba lagi.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (QueryException $e) {
            $this->handleDatabaseError($e);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan data: ' . $e->getMessage());
        }
    }

    /* ===============================
 | PUSH DATA ANTRIAN BPJS — REFACTORED
 | Menerima $isPoliSpesialis dari save() agar tidak query ulang
 =============================== */
    private function pushDataAntrian(bool $isPoliSpesialis = false): void
    {
        if ($this->formDaftar['klaimId'] === 'KR') {
            return;
        }

        if (!$isPoliSpesialis) {
            return;
        }

        // Skip jika sudah berhasil sebelumnya (cek tambahPendaftaran ATAU taskId3Status)
        $statusTambahPendaftaran = $this->formDaftar['taskIdPelayanan']['tambahPendaftaran'] ?? '';
        $statusTaskId3 = $this->formDaftar['taskIdPelayanan']['taskId3Status'] ?? '';
        if ($statusTambahPendaftaran == 200 || $statusTambahPendaftaran == 208 || $statusTaskId3 == 200 || $statusTaskId3 == 208) {
            return;
        }

        try {
            $dataAntrian = $this->prepareDataAntrian();
            $response = AntrianTrait::tambah_antrean($dataAntrian)->getOriginalContent();
            $code = $response['metadata']['code'] ?? '';
            $message = $response['metadata']['message'] ?? '';
            $isSuccess = $code == 200 || $code == 208;

            // Simpan kode ke taskIdPelayanan
            $this->formDaftar['taskIdPelayanan']['tambahPendaftaran'] = $code;

            // Log selalu — sukses maupun gagal — untuk audit trail
            \Log::info('BPJS Antrian tambah_antrean', [
                'rjNo' => $this->formDaftar['rjNo'] ?? null,
                'noBooking' => $dataAntrian['kodebooking'] ?? null,
                'poliId' => $dataAntrian['kodepoli'] ?? null,
                'code' => $code,
                'message' => $message,
                // Tampilkan errors validator jika ada (code 201)
                'errors' => $response['response'] ?? null,
                'payload_nik' => $dataAntrian['nik'] ?? null,
                'payload_nohp' => $dataAntrian['nohp'] ?? null,
            ]);

            $this->dispatch('toast', type: $isSuccess ? 'success' : 'error', message: 'Tambah Pendaftaran: ' . $message, title: $isSuccess ? 'Berhasil' : 'Gagal', position: 'top-right', duration: 5000);

            $this->updateTaskId1And2();
            $this->updateTaskId3();
        } catch (\Exception $e) {
            $this->handleAntrianError($e);
        }
    }

    /* ===============================
 | PREPARE DATA ANTRIAN — SANITASI NIK & NOHP
 =============================== */
    private function prepareDataAntrian(): array
    {
        $rjDate = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['rjDate']);

        $jadwalPraktek = $this->getJadwalPraktek($rjDate);
        $jamPraktek = substr($jadwalPraktek['mulai_praktek'], 0, 5) . '-' . substr($jadwalPraktek['selesai_praktek'], 0, 5);
        $estimasiDilayani = $rjDate->copy()->valueOf();

        $kuotaTotal = $jadwalPraktek['kuota'];
        $noAntrian = (int) $this->formDaftar['noAntrian'];
        $sisaKuota = max(0, $kuotaTotal - $noAntrian);

        if ($sisaKuota <= 0) {
            $this->dispatch('toast', type: 'warning', message: "PERINGATAN: Kuota praktek telah habis! (Kuota: {$kuotaTotal}, No. Antrian: {$noAntrian})", title: 'Kuota Habis', position: 'top-end');
        }

        // ── Sanitasi NIK ─────────────────────────────────────────────
        // Strip semua non-digit, pastikan 16 karakter persis untuk JKN
        $rawNik = $this->dataPasien['pasien']['identitas']['nik'] ?? '';
        $nik = preg_replace('/\D/', '', $rawNik);

        // ── Sanitasi NoHP ────────────────────────────────────────────
        // Strip semua non-digit (+62 / 62 → 08, spasi, strip, titik)
        $rawNohp = $this->dataPasien['pasien']['kontak']['nomerTelponSelulerPasien'] ?? '';
        $nohp = preg_replace('/\D/', '', $rawNohp);
        if (str_starts_with($nohp, '62')) {
            $nohp = '0' . substr($nohp, 2);
        }
        // Fallback: jika kosong setelah sanitasi, kirim '0' agar tidak gagal required
        if (empty($nohp)) {
            $nohp = '0';
            \Log::warning('BPJS Antrian: nomor HP pasien kosong', [
                'regNo' => $this->formDaftar['regNo'] ?? null,
                'rawNohp' => $rawNohp,
            ]);
        }

        return [
            'kodebooking' => $this->formDaftar['noBooking'],
            'jenispasien' => $this->getJenisPasien(),
            'nomorkartu' => $this->getNomorKartu(),
            'nik' => $nik,
            'nohp' => $nohp,
            'kodepoli' => $this->getKodePoli(),
            'namapoli' => $this->formDaftar['poliDesc'],
            'pasienbaru' => (int) ($this->formDaftar['passStatus'] === 'N'),
            'norm' => $this->formDaftar['regNo'],
            'tanggalperiksa' => $rjDate->format('Y-m-d'),
            'kodedokter' => $this->getKodeDokter(),
            'namadokter' => $this->formDaftar['drDesc'],
            'jampraktek' => $jamPraktek,
            'jeniskunjungan' => $this->getJenisKunjunganBPJS(),
            'nomorreferensi' => $this->formDaftar['noReferensi'] ?? '',
            'nomorantrean' => ($this->formDaftar['kdpolibpjs'] ?? $this->formDaftar['poliId']) . '-' . $this->formDaftar['noAntrian'],
            'angkaantrean' => (int) $this->formDaftar['noAntrian'],
            'estimasidilayani' => $estimasiDilayani,
            'sisakuotajkn' => $sisaKuota,
            'kuotajkn' => $kuotaTotal,
            'sisakuotanonjkn' => $sisaKuota,
            'kuotanonjkn' => $kuotaTotal,
            'keterangan' => 'Peserta harap 30 menit lebih awal guna pencatatan administrasi.',
        ];
    }

    /* ===============================
     | BUILD PAYLOAD
     =============================== */
    private function buildPayload(string $rjNo): array
    {
        $payload = [
            'rj_no' => $rjNo,
            'rj_date' => DB::raw("to_date('" . $this->formDaftar['rjDate'] . "','dd/mm/yyyy hh24:mi:ss')"),
            'reg_no' => $this->formDaftar['regNo'],
            'nobooking' => $this->formDaftar['noBooking'],
            'no_antrian' => $this->formDaftar['noAntrian'],
            'klaim_id' => $this->formDaftar['klaimId'],
            'poli_id' => $this->formDaftar['poliId'],
            'dr_id' => $this->formDaftar['drId'],
            'shift' => $this->formDaftar['shift'],
            'pass_status' => $this->formDaftar['passStatus'] ?? 'O',
            'cek_lab' => $this->formDaftar['cekLab'] ?? '0',
            'sl_codefrom' => $this->formDaftar['slCodeFrom'] ?? '02',
            'kunjungan_internal_status' => $this->formDaftar['kunjunganInternalStatus'] ?? '0',
            'waktu_masuk_pelayanan' => DB::raw("to_date('" . $this->formDaftar['rjDate'] . "','dd/mm/yyyy hh24:mi:ss')"),
            'vno_sep' => $this->formDaftar['sep']['noSep'] ?? '',
        ];

        // Kolom status hanya ditulis saat CREATE. Sesudahnya milik modul lain — erm_status
        // (TTD-E dokter), rj_status & txn_status (kasir) — sedangkan isian form adalah potret
        // saat form DIBUKA: ubah pendaftaran dari form yang lama terbuka dulu menimpa
        // erm_status 'L' kembali ke 'A', jadi kunjungan yang sudah di-TTD tak lagi Selesai.
        if ($this->formMode === 'create') {
            $payload['txn_status'] = $this->formDaftar['txnStatus'] ?? 'A';
            $payload['rj_status']  = $this->formDaftar['rjStatus'] ?? 'A';
            $payload['erm_status'] = $this->formDaftar['ermStatus'] ?? 'A';
        }

        // Mode CREATE: include admin prices dari JSON (sudah di-set oleh
        // recomputeAdminPrices() saat user pilih dokter / ubah klaim).
        // Mode UPDATE: skip — hormati nilai existing (kalau user pernah edit
        // via kasir admin, jangan ditimpa).
        if ($this->formMode === 'create') {
            // Safety: re-compute kalau JSON belum punya (mis. user lompat ke save
            // tanpa trigger LOV dokter — jarang terjadi, tapi defensive).
            if (!isset($this->formDaftar['rsAdmin'])) {
                $this->recomputeAdminPrices();
            }
            $payload['rs_admin']   = (int) ($this->formDaftar['rsAdmin'] ?? 0);
            $payload['rj_admin']   = (int) ($this->formDaftar['rjAdmin'] ?? 0);
            $payload['poli_price'] = (int) ($this->formDaftar['poliPrice'] ?? 0);
        }

        return $payload;
    }

    /**
     * Hitung & sync admin prices ke JSON ($this->formDaftar) berdasarkan
     * state current (drId, klaimId, klaimStatus, passStatus). Tidak menulis ke DB.
     *
     * Dipanggil saat user pilih dokter (rjFormDokter) dan saat klaimId berubah
     * via updated() hook — agar nilai admin selalu refleksi pilihan terakhir
     * sebelum save. Saat save (mode create), buildPayload() ambil nilai ini
     * untuk insert ke DB header.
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
            ->select('rs_admin', 'poli_price', 'poli_price_bpjs')
            ->where('dr_id', $drId)
            ->first();

        $klaimStatus = $this->formDaftar['klaimStatus']
            ?? (DB::table('rsmst_klaimtypes')->where('klaim_id', $klaimId)->value('klaim_status') ?? 'UMUM');

        $this->formDaftar['rsAdmin'] = (int) ($dokter->rs_admin ?? 0);

        // pass_status 'N' = boleh charge admin OB; selain N (mis. 'O' = Owner) → 0
        $this->formDaftar['rjAdmin'] = $passStatus === 'N'
            ? (int) (DB::table('rsmst_parameters')->where('par_id', 1)->value('par_value') ?? 0)
            : 0;

        $this->formDaftar['poliPrice'] = (int) ($klaimStatus === 'BPJS'
            ? ($dokter->poli_price_bpjs ?? 0)
            : ($dokter->poli_price ?? 0));
    }

    /**
     * Cek pasien sudah punya pendaftaran aktif (rj_status bukan 'F' batal) di dokter
     * yang sama pada tanggal kunjungan yang sama. Return rj_no existing bila ada,
     * null bila aman. Dipanggil 2x saat create: cek dini (sebelum push antrean/SEP
     * BPJS) dan cek otoritatif di dalam Cache::lock sebelum insert.
     *
     * Jalur klaim KR (resep kronis) dipisah: pasien sah punya kunjungan biasa
     * DAN entri kronis di dokter+hari yang sama — jadi KR hanya dibandingkan
     * dengan KR, non-KR hanya dengan non-KR.
     */
    private function cekDuplikatPendaftaran(): ?string
    {
        $regNo  = $this->formDaftar['regNo'] ?? '';
        $drId   = $this->formDaftar['drId'] ?? '';
        $rjDate = $this->formDaftar['rjDate'] ?? '';

        if (empty($regNo) || empty($drId) || empty($rjDate)) return null;

        $rjDateCarbon = Carbon::createFromFormat('d/m/Y H:i:s', $rjDate);

        $query = DB::table('rstxn_rjhdrs')
            ->where('reg_no', $regNo)
            ->where('dr_id', $drId)
            ->whereRaw("NVL(rj_status,'A') != 'F'")
            ->whereRaw("to_char(rj_date,'ddmmyyyy') = ?", [$rjDateCarbon->format('dmY')]);

        if (($this->formDaftar['klaimId'] ?? '') === 'KR') {
            $query->where('klaim_id', 'KR');
        } else {
            $query->whereRaw("NVL(klaim_id,'UM') != 'KR'");
        }

        $rjNoExisting = $query->value('rj_no');

        return $rjNoExisting ? (string) $rjNoExisting : null;
    }

    /* ===============================
     | SET DATA PRIMER
     =============================== */
    private function setDataPrimer(): void
    {
        $data = &$this->formDaftar;

        if (!empty($data['kunjunganId']) && $data['kunjunganId'] == 2) {
            $data['kunjunganInternalStatus'] = '1';
        }

        // Nomor yang sudah keluar dipakai terus: saat edit acuannya tabel, bukan isi form.
        // Nomor baru hanya dibuat kalau memang belum ada.
        $nomorPelayanan = null;
        if ($this->formMode === 'edit') {
            $nomorPelayanan = NomorPelayanan::ambilNomorYangSudahAda(NomorPelayanan::LAYANAN_RJ, $data['rjNo'] ?? null);
        } elseif (NomorPelayanan::nomorFormBolehDipakai(NomorPelayanan::LAYANAN_RJ, $data['noBooking'] ?? null)) {
            $nomorPelayanan = $data['noBooking'];
        }
        $data['noBooking'] = $nomorPelayanan ?? NomorPelayanan::buatNomorBaru(NomorPelayanan::LAYANAN_RJ);

        if (empty($data['rjNo'])) {
            // Placeholder agar lolos validateDataRJ() — rj_no asli di-generate ulang
            // di dalam Cache::lock('lock:rjno-seq') + DB::transaction saat insert.
            $maxRjNo = DB::table('rstxn_rjhdrs')->max('rj_no');
            $data['rjNo'] = $maxRjNo ? $maxRjNo + 1 : 1;
        }

        if (empty($data['noAntrian'])) {
            if (!empty($data['klaimId']) && $data['klaimId'] !== 'KR') {
                if (!empty($data['rjDate']) && !empty($data['drId'])) {
                    $rjDateCarbon = Carbon::createFromFormat('d/m/Y H:i:s', $data['rjDate']);

                    $data['noAntrian'] = $this->hitungNoAntrian($data['drId'], $rjDateCarbon);
                }
            } else {
                $data['noAntrian'] = 999;
            }
        }

        $data['taskIdPelayanan'] ??= [];

        if (empty($data['taskIdPelayanan']['taskId3']) && !empty($data['rjDate'])) {
            $data['taskIdPelayanan']['taskId3'] = $data['rjDate'];
        }
    }

    protected function rules(): array
    {
        $rules = [
            'formDaftar.regNo' => 'bail|required|exists:rsmst_pasiens,reg_no',
            'formDaftar.drId' => 'required|exists:rsmst_doctors,dr_id',
            'formDaftar.drDesc' => 'required|string',
            'formDaftar.poliId' => 'required|exists:rsmst_polis,poli_id',
            'formDaftar.poliDesc' => 'required|string',
            'formDaftar.kddrbpjs' => 'nullable|string',
            'formDaftar.kdpolibpjs' => 'nullable|string',
            'formDaftar.rjDate' => 'required|date_format:d/m/Y H:i:s',
            'formDaftar.rjNo' => 'required|numeric',
            'formDaftar.shift' => 'required|in:1,2,3',
            'formDaftar.noAntrian' => 'required|numeric|min:1|max:999',
            'formDaftar.noBooking' => 'required|string',
            'formDaftar.slCodeFrom' => 'required|in:01,02',
            'formDaftar.passStatus' => 'nullable|in:N,O',
            'formDaftar.rjStatus' => 'required|in:A,L,I,F',
            'formDaftar.txnStatus' => 'required|in:A,L,H',
            'formDaftar.ermStatus' => 'required|in:A,L',
            'formDaftar.cekLab' => 'required|in:0,1',
            'formDaftar.kunjunganInternalStatus' => 'required|in:0,1',
            'formDaftar.noReferensi' => 'nullable|string|min:3|max:19',
            'formDaftar.klaimId' => 'required|exists:rsmst_klaimtypes,klaim_id',
        ];

        if (($this->formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($this->formDaftar['klaimId'] ?? '') === 'JM') {
            $rules['formDaftar.noReferensi'] = 'bail|required|string|min:3|max:19';
        }

        if (($this->formDaftar['klaimStatus'] ?? '') === 'KRONIS') {
            $rules['formDaftar.noAntrian'] = 'required|numeric';
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'formDaftar.noReferensi.min' => ':attribute minimal :min karakter.',
            'formDaftar.noReferensi.max' => ':attribute maksimal :max karakter.',
            'formDaftar.noReferensi.required' => ':attribute wajib diisi.',
            'formDaftar.regNo.required' => ':attribute wajib diisi.',
            'formDaftar.regNo.exists' => ':attribute tidak ditemukan.',
            'formDaftar.drId.required' => ':attribute wajib diisi.',
            'formDaftar.drId.exists' => ':attribute tidak ditemukan.',
            'formDaftar.drDesc.required' => ':attribute wajib diisi.',
            'formDaftar.poliId.required' => ':attribute wajib diisi.',
            'formDaftar.poliId.exists' => ':attribute tidak ditemukan.',
            'formDaftar.poliDesc.required' => ':attribute wajib diisi.',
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
            'formDaftar.passStatus.in' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formDaftar.regNo' => 'Nomor Registrasi Pasien',
            'formDaftar.drId' => 'ID Dokter',
            'formDaftar.drDesc' => 'Nama Dokter',
            'formDaftar.poliId' => 'ID Poli',
            'formDaftar.poliDesc' => 'Nama Poli',
            'formDaftar.rjDate' => 'Tanggal Kunjungan',
            'formDaftar.rjNo' => 'Nomor Kunjungan',
            'formDaftar.shift' => 'Shift',
            'formDaftar.noAntrian' => 'Nomor Antrian',
            'formDaftar.noBooking' => 'Nomor Booking',
            'formDaftar.slCodeFrom' => 'Kode Sumber',
            'formDaftar.noReferensi' => 'Nomor Referensi',
            'formDaftar.klaimId' => 'ID Klaim',
            'formDaftar.passStatus' => 'Status pasien baru/lama',
            'formDaftar.rjStatus' => 'Status kunjungan',
            'formDaftar.txnStatus' => 'Status transaksi',
            'formDaftar.ermStatus' => 'Status rekam medis',
            'formDaftar.cekLab' => 'Status laboratorium',
            'formDaftar.kunjunganInternalStatus' => 'Status kunjungan internal',
        ];
    }

    /* ===============================
     | VALIDATE DATA RJ
     =============================== */
    private function validateDataRJ(): array
    {
        return $this->validate();
    }

    /* ===============================
     | UPDATE JSON DATA
     =============================== */
    /**
     * Field yang perubahannya layak muncul di Log Aktivitas, beserta labelnya.
     * Sengaja SUBSET dari $allowedFields: field teknis (sep, taskIdPelayanan,
     * *Status, kode BPJS) tidak dimasukkan supaya log tetap terbaca manusia.
     */
    private const LABEL_LOG_RJ = [
        'poliDesc'      => 'Poli',
        'drDesc'        => 'Dokter',
        'klaimId'       => 'Klaim',
        'rjDate'        => 'Waktu kunjungan',
        'shift'         => 'Shift',
        'noAntrian'     => 'No. Antrian',
        'kunjunganId'   => 'Jenis kunjungan',
        'noReferensi'   => 'No. Referensi',
    ];

    private function updateJsonData(string $rjNo): void
    {
        $allowedFields = ['regNo', 'drId', 'drDesc', 'poliId', 'poliDesc', 'kddrbpjs', 'kdpolibpjs', 'klaimId', 'kunjunganId', 'rjDate', 'shift', 'noAntrian', 'noBooking', 'slCodeFrom', 'passStatus', 'rjStatus', 'txnStatus', 'ermStatus', 'cekLab', 'kunjunganInternalStatus', 'noReferensi', 'postInap', 'internal12', 'internal12Desc', 'kontrol12', 'kontrol12Desc', 'taskIdPelayanan', 'sep', 'klaimStatus'];

        // Saat UPDATE, kunci yang dikelola modul lain TIDAK diambil dari potret form (lihat
        // buildPayload): status ikut kolom header terbaru lewat findDataRJ, dan dari
        // taskIdPelayanan hanya task 1–3 milik pendaftaran yang ditulis — task 4–7/99
        // (poli, apotek, batal) dicatat modul lain sesudah form dibuka.
        $kunciMilikLain = ['rjStatus', 'txnStatus', 'ermStatus', 'taskIdPelayanan'];
        $kunciTaskPendaftaran = ['tambahPendaftaran', 'taskId1', 'taskId1Status', 'taskId2', 'taskId2Status', 'taskId3', 'taskId3Status'];

        if ($this->formMode === 'create') {
            $this->updateJsonRJ($rjNo, $this->formDaftar);

            // Dipanggil dari dalam DB::transaction milik save() dan sesudah JSON
            // terbentuk, jadi appendAdminLogRJ (yang membaca lalu menulis ulang
            // JSON yang sama) aman di sini.
            $this->appendAdminLogRJ((int) $rjNo, 'Pendaftaran RJ - '
                . ($this->formDaftar['poliDesc'] ?? '-') . ', '
                . ($this->formDaftar['drDesc'] ?? '-') . ', klaim '
                . ($this->formDaftar['klaimId'] ?? '-'));

            return;
        }

        // GUARD anti data-loss: pastikan JSON existing benar-benar terbaca utuh.
        // Kalau kolom JSON ADA tapi gagal di-decode (mis. CLOB terpotong/rusak),
        // findDataRJ akan diam-diam fallback ke template kosong (tanpa EMR/TTV) —
        // kalau diteruskan, data EMR (TTV, anamnesa, dll.) tertimpa & hilang.
        // Maka: kalau raw JSON ADA tapi invalid → BATALKAN simpan (jangan timpa).
        $rawJson = OracleLob::read(
            DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->value('datadaftarpolirj_json'),
            'rstxn_rjhdrs', 'rj_no', $rjNo, 'datadaftarpolirj_json',
        );
        if (trim($rawJson) !== '') {
            $decoded = json_decode($rawJson, true);
            $rawValid = is_array($decoded) && isset($decoded['rjNo']) && (int) $decoded['rjNo'] === (int) $rjNo;
            if (! $rawValid) {
                throw new \RuntimeException('Data RJ existing gagal dibaca (JSON rusak/terpotong). Simpan dibatalkan agar data EMR (TTV, dll.) tidak hilang — muat ulang halaman lalu coba lagi.');
            }
        }

        $existingData = $this->findDataRJ($rjNo);

        if (empty($existingData)) {
            throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
        }

        // Potret sebelum digabung — dasar pembanding untuk log perubahan.
        $sebelum = $existingData;

        foreach (array_diff($allowedFields, $kunciMilikLain) as $field) {
            if (array_key_exists($field, $this->formDaftar)) {
                $existingData[$field] = $this->formDaftar[$field];
            }
        }

        $taskForm = array_intersect_key($this->formDaftar['taskIdPelayanan'] ?? [], array_flip($kunciTaskPendaftaran));
        $existingData['taskIdPelayanan'] = array_replace($existingData['taskIdPelayanan'] ?? [], $taskForm);

        $this->updateJsonRJ($rjNo, $existingData);

        // Hanya dicatat bila ada yang benar-benar berubah. Menyimpan tanpa mengubah
        // apa pun adalah kejadian biasa (buka lalu tutup form), dan mencatatnya cuma
        // menenggelamkan perubahan yang sungguhan.
        $ringkasan = LogPerubahan::ringkas($sebelum, $existingData, self::LABEL_LOG_RJ);
        if ($ringkasan !== '') {
            $this->appendAdminLogRJ((int) $rjNo, 'Ubah pendaftaran RJ - ' . $ringkasan);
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

        $this->syncFromDataDaftarPoliRJ();

        $noSep = $this->formDaftar['sep']['noSep'] ?? '';
        $sepInfo = $noSep ? " | SEP: {$noSep}" : '';

        $this->dispatch('toast', type: 'success', message: $message . $sepInfo);
        $this->dispatch('refresh-after-rj.saved');
    }

    /* ===============================
     | DB ERROR HANDLER
     =============================== */
    private function handleDatabaseError(QueryException $e): void
    {
        $errorCode = $e->errorInfo[1] ?? 0;

        $message = match ($errorCode) {
            1 => 'Duplikasi data, record sudah ada.',
            1400 => 'Field wajib tidak boleh kosong.',
            2291 => 'Data referensi tidak valid.',
            2292 => 'Data sedang digunakan, tidak dapat diubah.',
            8177 => 'Kesalahan constraint, periksa kembali data.',
            default => 'Kesalahan database: ' . $e->getMessage(),
        };

        $this->dispatch('toast', type: 'error', message: $message);

        \Log::error('Database error in save: ' . $e->getMessage(), [
            'rjNo' => $this->formDaftar['rjNo'] ?? null,
            'formMode' => $this->formMode,
        ]);
    }

    private function getJadwalPraktek(Carbon $rjDate): array
    {
        $dayMapping = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];
        $dayId = $dayMapping[$rjDate->format('l')] ?? 8;

        $jadwal = DB::table('scmst_scpolis')->select('scmst_scpolis.dr_id', DB::raw("nvl(mulai_praktek, '07:00:00') as mulai_praktek"), DB::raw("nvl(selesai_praktek, '13:00:00') as selesai_praktek"), DB::raw('nvl(kuota, 30) as kuota'))->where('dr_id', $this->formDaftar['drId'])->where('poli_id', $this->formDaftar['poliId'])->where('day_id', $dayId)->where('sc_poli_status_', 1)->orderBy('no_urut')->first();

        if (!$jadwal) {
            return ['mulai_praktek' => '07:00:00', 'selesai_praktek' => '13:00:00', 'kuota' => 30, '_not_found' => true];
        }

        return ['mulai_praktek' => $jadwal->mulai_praktek, 'selesai_praktek' => $jadwal->selesai_praktek, 'kuota' => (int) $jadwal->kuota, '_not_found' => false];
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

    private function getJenisPasien(): string
    {
        return $this->formDaftar['klaimId'] === 'JM' ? 'JKN' : 'NON JKN';
    }

    private function getNomorKartu(): string
    {
        return $this->formDaftar['klaimId'] === 'JM' ? $this->dataPasien['pasien']['identitas']['idbpjs'] ?? '' : '';
    }

    private function getKodePoli(): string
    {
        return $this->formDaftar['kdpolibpjs'] ?? $this->formDaftar['poliId'];
    }

    private function getKodeDokter(): string
    {
        return $this->formDaftar['kddrbpjs'] ?? $this->formDaftar['drId'];
    }

    private function getJenisKunjunganBPJS(): string
    {
        return match ($this->formDaftar['kunjunganId'] ?? '1') {
            '2' => '2',
            '3' => '3',
            '4' => '4',
            default => '1',
        };
    }

    private function resolveNoReferensi(array $reqSep): ?string
    {
        $kunjunganId = $this->formDaftar['kunjunganId'] ?? ($this->kunjunganId ?? '1');

        if ($kunjunganId === '3') {
            return $reqSep['request']['t_sep']['skdp']['noSurat'] ?? ($this->formDaftar['noReferensi'] ?? null);
        }

        return $reqSep['request']['t_sep']['rujukan']['noRujukan'] ?? ($this->formDaftar['noReferensi'] ?? null);
    }

    private function hitungNoAntrian(string $drId, Carbon $rjDateCarbon): int
    {
        $poliId = $this->formDaftar['poliId'] ?? null;

        $maxAntrianRjhdrs = (int) DB::table('rstxn_rjhdrs')
            ->where('dr_id', $drId)
            ->when($poliId, fn($q) => $q->where('poli_id', $poliId))
            ->where('klaim_id', '!=', 'KR')
            ->whereRaw("to_char(rj_date, 'ddmmyyyy') = ?", [$rjDateCarbon->format('dmY')])
            ->max('no_antrian');

        // angkaantrean bertipe VARCHAR2 — pakai to_number agar max numeric (bukan lex sort).
        $maxAntrianBooking = (int) DB::table('referensi_mobilejkn_bpjs as b')
            ->join('rsmst_doctors as d', 'd.kd_dr_bpjs', '=', 'b.kodedokter')
            ->where('d.dr_id', $drId)
            ->where('b.tanggalperiksa', $rjDateCarbon->format('Y-m-d'))
            ->selectRaw("nvl(max(to_number(b.angkaantrean)), 0) as maxq")
            ->value('maxq');

        return max($maxAntrianRjhdrs, $maxAntrianBooking) + 1;
    }

    private function updateTaskId3(): void
    {
        if (empty($this->formDaftar['taskIdPelayanan']['taskId3'])) {
            $this->formDaftar['taskIdPelayanan']['taskId3'] = $this->formDaftar['rjDate'];
        }

        $status = $this->formDaftar['taskIdPelayanan']['taskId3Status'] ?? '';
        if ($status == 200 || $status == 208) {
            $this->dispatch('toast', type: 'info', message: 'TaskId 3 sudah pernah dikirim ke BPJS.');
            return;
        }

        $waktu = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['taskIdPelayanan']['taskId3'], config('app.timezone'))->timestamp * 1000;
        $code3 = $this->pushDataTaskId($this->formDaftar['noBooking'], 3, $waktu);
        $this->formDaftar['taskIdPelayanan']['taskId3Status'] = $code3;
    }

    private function handleSepCreation(): void
    {
        $isBpjs = ($this->formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($this->formDaftar['klaimId'] ?? '') === 'JM';
        if (!$isBpjs) {
            return;
        }

        $sudahAdaSEP = !empty($this->formDaftar['sep']['noSep']);

        if (!$sudahAdaSEP && !empty($this->formDaftar['sep']['reqSep'])) {
            $this->pushInsertSEP($this->formDaftar['sep']['reqSep']);
        } elseif ($sudahAdaSEP && !empty($this->formDaftar['sep']['reqSep']) && $this->reqSepBerubah()) {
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

    private function updateTaskId1And2(): void
    {
        if (empty($this->dataPasien['pasien']['regDate'])) {
            return;
        }

        try {
            $rjFormatted = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['rjDate'])->format('Ymd');
            $regFormatted = Carbon::createFromFormat('d/m/Y H:i:s', $this->dataPasien['pasien']['regDate'])->format('Ymd');

            if ($rjFormatted === $regFormatted) {
                $this->formDaftar['taskIdPelayanan']['taskId1'] = $this->dataPasien['pasien']['regDate'];
                $waktu1 = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['taskIdPelayanan']['taskId1'], config('app.timezone'))->timestamp * 1000;
                $code1 = $this->pushDataTaskId($this->formDaftar['noBooking'], 1, $waktu1);
                $this->formDaftar['taskIdPelayanan']['taskId1Status'] = $code1;

                if (!empty($this->dataPasien['pasien']['regDateStore'])) {
                    $this->formDaftar['taskIdPelayanan']['taskId2'] = $this->dataPasien['pasien']['regDateStore'];
                    $waktu2 = Carbon::createFromFormat('d/m/Y H:i:s', $this->formDaftar['taskIdPelayanan']['taskId2'], config('app.timezone'))->timestamp * 1000;
                    $code2 = $this->pushDataTaskId($this->formDaftar['noBooking'], 2, $waktu2);
                    $this->formDaftar['taskIdPelayanan']['taskId2Status'] = $code2;
                }
            }
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'warning', message: 'Gagal update Task ID: ' . $e->getMessage(), title: 'Warning');
        }
    }

    private function pushDataTaskId($noBooking, $taskId, $time): int|string
    {
        // Static call — tidak bisa $this-> karena trait conflict
        $response = AntrianTrait::update_antrean($noBooking, $taskId, $time, '')->getOriginalContent();
        $code = $response['metadata']['code'] ?? '';
        $message = $response['metadata']['message'] ?? '';
        $isSuccess = $code == 200 || $code == 208;

        $this->dispatch('toast', type: $isSuccess ? 'success' : 'error', message: "Task Id {$taskId} {$code} {$message}", title: $isSuccess ? 'Berhasil' : 'Gagal');

        return $code;
    }

    private function handleAntrianError(\Exception $e): void
    {
        $this->dispatch('toast', type: 'error', message: 'Gagal push antrian BPJS: ' . $e->getMessage());
    }

    /* ===============================
     | PUSH INSERT SEP
     | Static call VclaimTrait:: — tidak bisa use bersamaan dengan AntrianTrait (method conflict)
     =============================== */
    private function pushInsertSEP(array $reqSep): void
    {
        if (empty($reqSep)) {
            $this->dispatch('toast', type: 'warning', message: 'Data request SEP kosong, tidak dapat membuat SEP.');
            return;
        }

        try {
            // Static call — tidak bisa $this-> karena VclaimTrait & AntrianTrait conflict
            $response = VclaimTrait::sep_insert($reqSep)->getOriginalContent();
            $code = $response['metadata']['code'] ?? 500;

            if ($code == 200) {
                $this->handleInsertSepSuccess($response, $reqSep);
            } else {
                $this->handleInsertSepError($response);
            }
        } catch (\Exception $e) {
            $this->handleInsertSepException($e);
        }
    }

    private function handleInsertSepSuccess(array $response, array $reqSep): void
    {
        $sepData = $response['response']['sep'] ?? null;

        if (!$sepData) {
            $this->dispatch('toast', type: 'error', message: 'Response SEP tidak valid: data SEP tidak ditemukan.');
            return;
        }

        $this->formDaftar['sep'] = [
            'noSep' => $sepData['noSep'] ?? '',
            'reqSep' => $reqSep,
            'resSep' => $sepData,
            'created_at' => Carbon::now()->format('d/m/Y H:i:s'),
        ];

        $this->formDaftar['noReferensi'] = $this->resolveNoReferensi($reqSep);
        $this->reqSepTersimpan = $reqSep;

        // Persist SEGERA — jangan menunggu alur simpan lain; SEP di BPJS
        // sudah tercipta dan tidak boleh yatim.
        $this->persistSepNode();

        $this->dispatch('toast', type: 'success', message: "SEP berhasil dibuat: {$sepData['noSep']}");
        $this->incrementVersion('modal');
    }

    /**
     * Tulis node sep + noReferensi + kolom vno_sep dalam transaksi kecil
     * TERPISAH dari alur simpan utama. Baca fresh dari DB lalu timpa hanya
     * key terkait SEP (pola array_replace parsial — jangan replace penuh,
     * lihat catatan reload-DB+replace).
     */
    private function persistSepNode(string $konteks = 'tercipta'): void
    {
        $rjNo = $this->formDaftar['rjNo'] ?? null;
        if (empty($rjNo)) {
            // Row RJ belum ada — seharusnya tak terjadi setelah reorder simpan-dulu.
            $this->dispatch('toast', type: 'warning', message: 'SEP ' . $konteks . ' tapi No. RJ belum ada — noSep: ' . ($this->formDaftar['sep']['noSep'] ?? '-') . '. Simpan ulang pendaftaran.');
            return;
        }

        try {
            DB::transaction(function () use ($rjNo) {
                $this->lockRJRow($rjNo);

                $fresh = $this->findDataRJ($rjNo) ?: $this->formDaftar;
                $fresh['sep'] = $this->formDaftar['sep'] ?? [];
                if (array_key_exists('noReferensi', $this->formDaftar)) {
                    $fresh['noReferensi'] = $this->formDaftar['noReferensi'];
                }
                $this->updateJsonRJ($rjNo, $fresh);

                DB::table('rstxn_rjhdrs')
                    ->where('rj_no', $rjNo)
                    ->update(['vno_sep' => $this->formDaftar['sep']['noSep'] ?? '']);
            });
        } catch (\Throwable $e) {
            // SEP sudah ada di BPJS — beri tahu noSep-nya supaya bisa dicatat manual.
            $this->dispatch('toast', type: 'error', message: 'SEP ' . ($this->formDaftar['sep']['noSep'] ?? '-') . ' ' . $konteks . ' di BPJS tapi GAGAL tercatat lokal: ' . $e->getMessage() . ' — ulangi Simpan tanpa menutup form.', duration: 10000);
        }
    }

    private function handleInsertSepError(array $response): void
    {
        $code = $response['metadata']['code'] ?? 500;
        $message = $response['metadata']['message'] ?? 'Gagal membuat SEP';
        $this->dispatch('toast', type: 'error', message: "Gagal membuat SEP: {$message} ({$code})");
    }

    private function handleInsertSepException(\Exception $e): void
    {
        $this->dispatch('toast', type: 'error', message: 'Terjadi kesalahan saat menghubungi server BPJS: ' . $e->getMessage());
    }

    /* ===============================
     | PUSH UPDATE SEP
     | Static call VclaimTrait:: — tidak bisa use bersamaan dengan AntrianTrait (method conflict)
     =============================== */
    private function pushUpdateSEP(array $reqSepUpdate): void
    {
        if (empty($reqSepUpdate)) {
            return;
        }

        try {
            $reqUpdate = $this->formatUpdateSepRequest($reqSepUpdate);
            // Static call — tidak bisa $this-> karena VclaimTrait & AntrianTrait conflict
            $response = VclaimTrait::sep_update($reqUpdate)->getOriginalContent();
            $code = $response['metadata']['code'] ?? 500;

            if ($code == 200) {
                $this->handleUpdateSepSuccess($response);
            } else {
                $this->handleUpdateSepError($response);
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
        $this->formDaftar['noReferensi'] = $this->resolveNoReferensi($this->reqSepTersimpan);
        $this->persistSepNode('ditolak perubahannya');
        $this->incrementVersion('modal');
        $this->dispatch('toast', type: 'warning', message: $alasan . ' — perubahan SEP dibatalkan, isi lokal dikembalikan sesuai yang tercatat di BPJS.', duration: 10000);
    }

    private function formatUpdateSepRequest(array $reqSepUpdate): array
    {
        $noSep = $reqSepUpdate['request']['t_sep']['noSep'] ?? ($this->formDaftar['sep']['noSep'] ?? '');

        if (empty($noSep)) {
            throw new \RuntimeException('Nomor SEP tidak ditemukan untuk update.');
        }

        $t = $reqSepUpdate['request']['t_sep'];

        return [
            'request' => [
                't_sep' => [
                    'noSep' => $noSep,
                    'klsRawat' => [
                        'klsRawatHak' => $t['klsRawat']['klsRawatHak'] ?? '',
                        'klsRawatNaik' => $t['klsRawat']['klsRawatNaik'] ?? '',
                        'pembiayaan' => $t['klsRawat']['pembiayaan'] ?? '',
                        'penanggungJawab' => $t['klsRawat']['penanggungJawab'] ?? '',
                    ],
                    'noMR' => $t['noMR'] ?? '',
                    'catatan' => $t['catatan'] ?? '',
                    'diagAwal' => $t['diagAwal'] ?? '',
                    'poli' => ['tujuan' => $t['poli']['tujuan'] ?? '', 'eksekutif' => $t['poli']['eksekutif'] ?? '0'],
                    'cob' => ['cob' => $t['cob']['cob'] ?? '0'],
                    'katarak' => ['katarak' => $t['katarak']['katarak'] ?? '0'],
                    'jaminan' => [
                        'lakaLantas' => $t['jaminan']['lakaLantas'] ?? '0',
                        'penjamin' => [
                            'tglKejadian' => $t['jaminan']['penjamin']['tglKejadian'] ?? '',
                            'keterangan' => $t['jaminan']['penjamin']['keterangan'] ?? '',
                            'suplesi' => [
                                'suplesi' => $t['jaminan']['penjamin']['suplesi']['suplesi'] ?? '0',
                                'noSepSuplesi' => $t['jaminan']['penjamin']['suplesi']['noSepSuplesi'] ?? '',
                                'lokasiLaka' => [
                                    'kdPropinsi' => $t['jaminan']['penjamin']['suplesi']['lokasiLaka']['kdPropinsi'] ?? '',
                                    'kdKabupaten' => $t['jaminan']['penjamin']['suplesi']['lokasiLaka']['kdKabupaten'] ?? '',
                                    'kdKecamatan' => $t['jaminan']['penjamin']['suplesi']['lokasiLaka']['kdKecamatan'] ?? '',
                                ],
                            ],
                        ],
                    ],
                    'dpjpLayan' => $t['dpjpLayan'] ?? '',
                    'noTelp' => $t['noTelp'] ?? '',
                    'user' => 'siRUS',
                ],
            ],
        ];
    }

    private function handleUpdateSepSuccess(array $response): void
    {
        $code = $response['metadata']['code'] ?? 200;
        $message = $response['metadata']['message'] ?? 'SEP berhasil diupdate';
        $this->dispatch('toast', type: 'success', message: "Update SEP ({$code}): {$message}");
        $this->formDaftar['sep']['updated_at'] = Carbon::now()->format('d/m/Y H:i:s');
        $this->reqSepTersimpan = $this->formDaftar['sep']['reqSep'] ?? [];
        $this->persistSepNode();
    }

    private function handleUpdateSepError(array $response): void
    {
        $code = $response['metadata']['code'] ?? 500;
        $message = $response['metadata']['message'] ?? 'Gagal update SEP';
        $this->batalkanPerubahanSep("Update SEP ditolak BPJS ({$code}): {$message}");
    }

    /* ===============================
     | LOV HANDLERS
     =============================== */
    #[On('lov.selected.rjFormPasien')]
    public function rjFormPasien(string $target, array $payload): void
    {
        $this->formDaftar['regNo'] = $payload['reg_no'] ?? '';
        $this->formDaftar['regName'] = $payload['reg_name'] ?? '';
        $this->dataPasien = $this->findDataMasterPasien($this->formDaftar['regNo'] ?? '');
        $this->incrementVersion('pasien');
        $this->incrementVersion('modal');
        $this->dispatch('focus-cari-dokter');
    }

    #[On('lov.selected.rjFormDokter')]
    public function rjFormDokter(string $target, array $payload): void
    {
        $this->formDaftar['drId'] = $payload['dr_id'] ?? '';
        $this->formDaftar['drDesc'] = $payload['dr_name'] ?? '';
        $this->formDaftar['poliId'] = $payload['poli_id'] ?? '';
        $this->formDaftar['poliDesc'] = $payload['poli_desc'] ?? '';
        $this->formDaftar['kddrbpjs'] = $payload['kd_dr_bpjs'] ?? '';
        $this->formDaftar['kdpolibpjs'] = $payload['kd_poli_bpjs'] ?? '';

        // Auto-set tarif admin dari master dokter (rs_admin, poli_price/poli_price_bpjs)
        $this->recomputeAdminPrices();

        $this->incrementVersion('dokter');
        $this->incrementVersion('modal');
        $this->dispatch('focus-klaim-options');
    }

    /* ===============================
     | SEP HANDLERS
     =============================== */
    /**
     * SEP dihapus di BPJS dari modal VClaim: kosongkan node sep (termasuk reqSep,
     * supaya simpan berikutnya tidak menerbitkan SEP baru diam-diam) + vno_sep.
     */
    #[On('sep-deleted')]
    public function handleSepDeleted(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'rj.daftar.tambah' : 'rj.daftar.ubah');

        $this->formDaftar['sep'] = ['noSep' => '', 'reqSep' => [], 'resSep' => []];
        $this->reqSepTersimpan = [];
        $this->persistSepNode('terhapus');
        $this->incrementVersion('modal');
    }

    #[On('sep-generated')]
    public function handleSepGenerated($reqSep): void
    {
        Gate::authorize($this->formMode === 'create' ? 'rj.daftar.tambah' : 'rj.daftar.ubah');

        $this->formDaftar['sep']['reqSep'] = $reqSep;
        $this->formDaftar['noReferensi'] = $this->resolveNoReferensi($reqSep);
        $this->incrementVersion('modal');
        $this->dispatch('toast', type: 'success', message: 'Request SEP berhasil diterima');
    }

    public function openVclaimModal(): void
    {
        if (empty($this->formDaftar['regNo'])) {
            $this->dispatch('toast', type: 'error', message: 'Silakan pilih pasien terlebih dahulu.');
            return;
        }

        $isBpjs = ($this->formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($this->formDaftar['klaimId'] ?? '') === 'JM';

        if (!$isBpjs) {
            $this->dispatch('toast', type: 'error', message: 'Fitur SEP hanya untuk pasien BPJS (Jenis Klaim JM).');
            return;
        }

        if (empty($this->formDaftar['drId'])) {
            $this->dispatch('toast', type: 'error', message: 'Silakan pilih dokter/poli terlebih dahulu.');
            return;
        }

        $this->dispatch('open-vclaim-modal', rjNo: $this->rjNo, regNo: $this->formDaftar['regNo'], drId: $this->formDaftar['drId'], drDesc: $this->formDaftar['drDesc'], poliId: $this->formDaftar['poliId'], poliDesc: $this->formDaftar['poliDesc'], kdpolibpjs: $this->formDaftar['kdpolibpjs'] ?? null, kunjunganId: $this->kunjunganId, kontrol12: $this->kontrol12, internal12: $this->internal12, postInap: $this->formDaftar['postInap'] ?? false, noReferensi: $this->formDaftar['noReferensi'] ?? null, sepData: $this->formDaftar['sep'] ?? []);
    }

    public function cetakSEP(): void
    {
        if (empty($this->formDaftar['sep']['noSep'])) {
            $this->dispatch('toast', type: 'error', message: 'Tidak ada SEP untuk dicetak.');
            return;
        }
        $this->dispatch('cetak-sep-rj.open', rjNo: $this->rjNo);
    }

    /* Cetak Etiket (download PDF) — trigger sibling <cetak-etiket> page-level
       via global event. Pakai No. Registrasi pasien yang sedang dibuka. */
    public function cetakEtiket(): void
    {
        $regNo = $this->formDaftar['regNo'] ?? '';
        if (trim($regNo) === '') {
            $this->dispatch('toast', type: 'error', message: 'Pilih pasien terlebih dahulu.');
            return;
        }
        $this->dispatch('cetak-etiket.open', regNo: $regNo);
    }

    /* Auto-Print Etiket (silent) via sirus-print-agent.exe — trigger sibling
       <cetak-etiket-auto> page-level via global event ke printer "etiket". */
    public function autoPrintEtiket(): void
    {
        $regNo = $this->formDaftar['regNo'] ?? '';
        if (trim($regNo) === '') {
            $this->dispatch('toast', type: 'error', message: 'Pilih pasien terlebih dahulu.');
            return;
        }
        $this->dispatch('cetak-etiket-auto.print', regNo: $regNo);
    }

    /* Scan Wajah BPJS via sirus-frista-agent.exe — trigger sibling
       <scan-wajah-frista> page-level via global event. */
    public function scanWajahFrista(): void
    {
        $regNo = $this->formDaftar['regNo'] ?? '';
        if (trim($regNo) === '') {
            $this->dispatch('toast', type: 'error', message: 'Pilih pasien terlebih dahulu.');
            return;
        }
        $this->dispatch('scan-wajah-frista.buka', regNo: $regNo);
    }

    /* ===============================
     | SATU SEHAT
     =============================== */
    // Modal Satu Sehat pindah ke komponen sendiri satu-sehat-rj-actions.
    // Trigger dispatch event 'daftar-rj.satu-sehat.open' yang ditangkap
    // oleh komponen tersebut (lihat embed di bawah).

    /* ===============================
     | iDRG (E-Klaim Kemenkes)
     =============================== */
    // Modal iDRG/INACBG full pindah ke SFC idrg-rj-actions (sibling component).
    // Trigger lewat dispatch event 'daftar-rj.idrg.open' yang ditangkap oleh
    // idrg-rj-actions di file ini paling bawah.


    /* ===============================
     | UPDATED HOOKS
     =============================== */
    public function updated($name, $value): void
    {
        if ($name === 'formDaftar.rjDate' && !empty($value)) {
            try {
                $time = Carbon::createFromFormat('d/m/Y H:i:s', $value)->format('H:i:s');
                $this->formDaftar['shift'] = $this->resolveShiftByTime($time);
            } catch (\Throwable $e) {
                // Format belum valid (user masih mengetik) — biarkan shift apa adanya
            }
        }

        if (in_array($name, ['formDaftar.regNo'])) {
            $this->incrementVersion('pasien');
            $this->incrementVersion('modal');
        }

        if ($name === 'formDaftar.drId') {
            $this->incrementVersion('dokter');
            $this->incrementVersion('modal');
        }

        if (in_array($name, ['klaimId', 'kunjunganId', 'kontrol12', 'internal12'])) {
            $this->incrementVersion('modal');
        }

        if ($name === 'klaimId') {
            $this->klaimId = $value;
            $this->formDaftar['klaimId'] = $value;
            $this->formDaftar['klaimStatus'] = DB::table('rsmst_klaimtypes')->where('klaim_id', $value)->value('klaim_status') ?? 'UMUM';
            $this->kunjunganId = '1';
            $this->formDaftar['kunjunganId'] = '1';
            $this->resetKontrolInternal();

            // Re-hitung tarif admin: Kronis → 0, BPJS pakai poli_price_bpjs, dst.
            $this->recomputeAdminPrices();
        }

        if ($name === 'kunjunganId') {
            $this->kunjunganId = $value;
            $this->formDaftar['kunjunganId'] = $value;
            $this->formDaftar['postInap'] = false;
            $this->resetKontrolInternal();
            $this->dispatch('focus-no-referensi');
        }

        if ($name === 'kontrol12') {
            $this->kontrol12 = $value;
            $this->formDaftar['kontrol12'] = $value;
            $this->formDaftar['kontrol12Desc'] = collect($this->kontrol12Options)->first(fn($o) => $o['kontrol12'] === $value)['kontrol12Desc'] ?? '-';
        }

        if ($name === 'internal12') {
            $this->internal12 = $value;
            $this->formDaftar['internal12'] = $value;
            $this->formDaftar['internal12Desc'] = collect($this->internal12Options)->first(fn($o) => $o['internal12'] === $value)['internal12Desc'] ?? '-';
        }
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function resetKontrolInternal(): void
    {
        $this->kontrol12 = '1';
        $this->internal12 = '1';
        $this->formDaftar['kontrol12'] = '1';
        $this->formDaftar['internal12'] = '1';
        $this->formDaftar['kontrol12Desc'] = collect($this->kontrol12Options)->first(fn($o) => $o['kontrol12'] === '1')['kontrol12Desc'] ?? '-';
        $this->formDaftar['internal12Desc'] = collect($this->internal12Options)->first(fn($o) => $o['internal12'] === '1')['internal12Desc'] ?? '-';
    }

    private function syncFromDataDaftarPoliRJ(): void
    {
        $this->klaimId = $this->formDaftar['klaimId'] ?? 'UM';
        $this->kunjunganId = $this->formDaftar['kunjunganId'] ?? '1';
        $this->kontrol12 = $this->formDaftar['kontrol12'] ?? '1';
        $this->internal12 = $this->formDaftar['internal12'] ?? '1';

        $this->formDaftar['kontrol12Desc'] = collect($this->kontrol12Options)->first(fn($o) => $o['kontrol12'] === $this->kontrol12)['kontrol12Desc'] ?? '-';
        $this->formDaftar['internal12Desc'] = collect($this->internal12Options)->first(fn($o) => $o['internal12'] === $this->internal12)['internal12Desc'] ?? '-';
    }

    protected function resetForm(): void
    {
        $this->modalTerbuka = false;
        $this->reset(['rjNo', 'formDaftar']);
        $this->resetVersion();
        $this->klaimId = 'UM';
        $this->kunjunganId = '1';
        $this->kontrol12 = '1';
        $this->internal12 = '1';
        $this->formMode = 'create';

        $this->formDaftar['rjDate'] = Carbon::now()->format('d/m/Y H:i:s');
        $this->formDaftar['regNo'] = '';
        $this->formDaftar['regName'] = '';
        $this->formDaftar['drId'] = null;
        $this->formDaftar['drDesc'] = '';
        $this->formDaftar['poliId'] = null;
        $this->formDaftar['poliDesc'] = '';
        $this->formDaftar['passStatus'] = 'O';
    }
};
?>
{{-- Blade template tidak ada perubahan --}}
<div>
    <x-modal name="rj-actions" size="full" height="full" focusable>
        {{-- Isi modal hanya ada saat modal terbuka (flag $modalTerbuka, bukan $rjNo — mode create tanpa rjNo):
             tertutup = nol komponen (LOV pasien/dokter, vclaim tidak ikut di-mount), tutup = dihapus. --}}
        @if ($modalTerbuka)
        <x-dirty-modal-content
            name="rj-actions"
            event="refresh-after-rj.saved"
            label="Rawat Jalan"
            :wireKey="$this->renderKey('modal', [$formMode, $rjNo ?? 'new'])">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Data Rawat Jalan' : 'Tambah Data Rawat Jalan'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="RJ" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                Kelola data pendaftaran dan pelayanan pasien rawat jalan.
                <x-slot:badge>
                    <x-badge
                        :variant="$formMode === 'edit' ? 'warning' : 'success'">{{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}</x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- Tanggal & Shift (dulu di header) --}}
            <div class="flex flex-wrap items-center gap-2 px-6 py-2 border-b border-hairline dark:border-gray-700">
                <div class="flex gap-4">
                    <div class="flex-1">
                        <x-input-label value="Tanggal RJ" />
                        <x-text-input wire:model.live="formDaftar.rjDate" class="block w-full"
                            :error="$errors->has('formDaftar.rjDate')" :disabled="$isFormLocked || $formMode === 'edit'" />
                        <x-input-error :messages="$errors->get('formDaftar.rjDate')" class="mt-1" />
                    </div>
                    <div class="w-36">
                        <x-input-label value="Shift" />
                        <x-select-input wire:model.live="formDaftar.shift" class="w-full mt-1 sm:w-36"
                            :error="$errors->has('formDaftar.shift')" :disabled="$isFormLocked || $formMode === 'edit'">
                            <option value="">-- Pilih Shift --</option>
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
                x-on:focus-cari-pasien.window="$nextTick(() => setTimeout(() => $refs.lovPasien?.querySelector('input')?.focus(), 150))"
                x-on:focus-cari-dokter.window="$nextTick(() => setTimeout(() => $refs.lovDokter?.querySelector('input')?.focus(), 150))"
                x-on:focus-klaim-options.window="$nextTick(() => setTimeout(() => $refs.klaimOptions?.querySelector('input[type=radio]')?.focus(), 150))"
                x-on:focus-no-referensi.window="$nextTick(() => setTimeout(() => $refs.inputNoReferensi?.querySelector('input')?.focus(), 150))">
                <div class="max-w-full mx-auto">
                    <div class="p-1 space-y-1">
                        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">

                            {{-- KOLOM KIRI --}}
                            <div
                                class="p-6 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                                <div>
                                    <div class="mt-2">
                                        <x-toggle wire:model.live="formDaftar.passStatus" trueValue="N"
                                            falseValue="O" label="Pasien Baru" :disabled="$isFormLocked" />
                                    </div>
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Jika tidak dicentang maka
                                        dianggap Pasien Lama.</p>
                                    <x-input-error :messages="$errors->get('formDaftar.passStatus')" class="mt-1" />
                                </div>
                                <div class="mt-2" x-ref="lovPasien">
                                    <livewire:lov.pasien.lov-pasien target="rjFormPasien" :initialRegNo="$formDaftar['regNo'] ?? ''"
                                        :disabled="$isFormLocked || $formMode === 'edit'" />
                                    <x-input-error :messages="$errors->get('formDaftar.regNo')" class="mt-1" />
                                </div>
                                <div class="mt-2" x-ref="lovDokter">
                                    <livewire:lov.dokter.lov-dokter label="Cari Dokter - Poli" target="rjFormDokter"
                                        :initialDrId="$formDaftar['drId'] ?? null" :disabled="$isFormLocked" />
                                    <x-input-error :messages="$errors->get('formDaftar.drId')" class="mt-1" />
                                    <x-input-error :messages="$errors->get('formDaftar.drDesc')" class="mt-1" />
                                    <x-input-error :messages="$errors->get('formDaftar.poliId')" class="mt-1" />
                                    <x-input-error :messages="$errors->get('formDaftar.poliDesc')" class="mt-1" />
                                </div>
                                <div x-ref="klaimOptions">
                                    <x-input-label value="Jenis Klaim" />
                                    <div class="grid grid-cols-5 gap-2 mt-2">
                                        @foreach ($klaimOptions ?? [] as $klaim)
                                            <x-radio-button :label="$klaim['klaimDesc']" :value="(string) $klaim['klaimId']" name="klaimId"
                                                wire:model.live="klaimId" :disabled="$isFormLocked" />
                                        @endforeach
                                    </div>
                                    <x-input-error :messages="$errors->get('formDaftar.klaimId')" class="mt-1" />
                                </div>
                            </div>

                            {{-- KOLOM KANAN --}}
                            <div
                                class="p-6 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                                @if (($formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($formDaftar['klaimId'] ?? '') === 'JM')
                                    <div>
                                        <x-input-label value="Jenis Kunjungan" />
                                        <div class="grid grid-cols-4 gap-2">
                                            @foreach ($kunjunganOptions ?? [] as $kunjungan)
                                                <x-radio-button :label="$kunjungan['kunjunganDesc']" :value="$kunjungan['kunjunganId']" name="kunjunganId"
                                                    wire:model.live="kunjunganId" :disabled="$isFormLocked" />
                                            @endforeach
                                        </div>
                                        <div class="mt-2">
                                            @if (($formDaftar['kunjunganId'] ?? '') === '3')
                                                <x-toggle wire:model.live="formDaftar.postInap" trueValue="1"
                                                    falseValue="0" label="Post Inap" :disabled="$isFormLocked" />
                                            @endif
                                            <div class="grid grid-cols-2 gap-2 mt-2">
                                                @if ($kunjunganId === '2')
                                                    @foreach ($internal12Options ?? [] as $internal)
                                                        <x-radio-button :label="__($internal['internal12Desc'])"
                                                            value="{{ $internal['internal12'] }}" name="internal12"
                                                            wire:model.live="internal12" :disabled="$isFormLocked" />
                                                    @endforeach
                                                @endif
                                                @if ($kunjunganId === '3')
                                                    @foreach ($kontrol12Options ?? [] as $kontrol)
                                                        <x-radio-button :label="__($kontrol['kontrol12Desc'])"
                                                            value="{{ $kontrol['kontrol12'] }}" name="kontrol12"
                                                            wire:model.live="kontrol12" :disabled="$isFormLocked" />
                                                    @endforeach
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                    <div class="space-y-3">
                                        <div class="grid" x-ref="inputNoReferensi">
                                            <x-input-label value="No Referensi" />
                                            <x-text-input wire:model.live="formDaftar.noReferensi"
                                                :disabled="$isFormLocked" />
                                            <x-input-error :messages="$errors->get('formDaftar.noReferensi')" />
                                            <p class="mt-1 text-xs text-muted dark:text-gray-400">di isi dgn : (No
                                                Rujukan untuk FKTP/FKTL) (SKDP untuk Kontrol/Rujukan Internal)</p>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2 mt-2">
                                            <x-info-button type="button" wire:click="openVclaimModal"
                                                class="gap-2 text-xs">
                                                <x-ikon nama="dokumen" />
                                                Kelola SEP BPJS
                                            </x-info-button>
                                            @if (!empty($formDaftar['sep']['noSep']))
                                                <div
                                                    class="flex items-center gap-2 px-3 py-1 text-xs text-green-700 bg-green-100 rounded-full dark:bg-green-900/30 dark:text-green-300">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                                        viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round"
                                                            stroke-width="2"
                                                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                    SEP: {{ $formDaftar['sep']['noSep'] }}
                                                </div>
                                                <x-cetak-button wire:click="cetakSEP" title="Cetak SEP" />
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
                                                class="flex items-center gap-2 px-3 py-2 mt-1 text-sm border border-blue-200 rounded-lg bg-blue-50 dark:bg-blue-900/20 dark:border-blue-800">
                                                <svg class="w-5 h-5 text-blue-500" fill="none"
                                                    stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                                <div class="flex-1">
                                                    <span
                                                        class="text-xs font-medium text-blue-700 dark:text-blue-300">SEP
                                                        Aktif:</span>
                                                    <span
                                                        class="ml-2 font-mono text-sm font-semibold text-blue-800 dark:text-blue-200">{{ $formDaftar['sep']['noSep'] }}</span>
                                                </div>
                                                <span
                                                    class="text-xs text-blue-600 dark:text-blue-400">{{ Carbon::parse($formDaftar['sep']['resSep']['tglSEP'] ?? now())->format('d/m/Y') }}</span>
                                            </div>
                                        @endif
                                        <livewire:pages::transaksi.rj.daftar-rj.vclaim-rj-actions :initialRjNo="$rjNo ?? null"
                                            wire:key="vclaim-rj-actions-{{ $rjNo ?? 'new' }}" />
                                        <div class="grid">
                                            <x-input-label value="No SEP" />
                                            <x-text-input wire:model.live="formDaftar.sep.noSep"
                                                :disabled="$isFormLocked" x-ref="inputNoSep" />
                                            <x-input-error :messages="$errors->get('formDaftar.sep.noSep')" class="mt-1" />
                                        </div>
                                    </div>
                                @endif
                            </div>

                        </div>
                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <a href="{{ route('master.pasien') }}" wire:navigate>
                            <x-ghost-button type="button">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                </svg>
                                Master Pasien
                            </x-ghost-button>
                        </a>

                        {{-- Cetak Etiket (download PDF) — pindahan dari aksi per-baris Daftar RJ.
                             Tampil hanya jika pasien sudah dipilih (ada No. Registrasi). --}}
                        @if (trim($formDaftar['regNo'] ?? '') !== '')
                            <x-cetak-button wire:click="cetakEtiket" label="Etiket" />

                            {{-- Print Etiket via sirus-print-agent (silent, langsung ke printer "etiket") --}}
                            <x-secondary-button type="button" wire:click="autoPrintEtiket"
                                wire:loading.attr="disabled" wire:target="autoPrintEtiket"
                                title="Cetak langsung (silent) via local print agent ke printer 'etiket'">
                                <span wire:loading.remove wire:target="autoPrintEtiket"
                                    class="flex items-center gap-1">
                                    <x-ikon nama="cetak" />
                                    Print Etiket
                                </span>
                                <span wire:loading wire:target="autoPrintEtiket"
                                    class="flex items-center gap-1">
                                    <x-loading />
                                    Mencetak...
                                </span>
                            </x-secondary-button>
                        @endif

                        {{-- Scan Wajah (FRISTA) — HANYA pasien BPJS yang punya No. Kartu.
                             Via sirus-frista-agent (localhost:9998): buka FRISTA + auto-login + ketik No. Kartu. --}}
                        @if ((($formDaftar['klaimStatus'] ?? '') === 'BPJS' || ($formDaftar['klaimId'] ?? '') === 'JM') && trim($dataPasien['pasien']['identitas']['idbpjs'] ?? '') !== '')
                            <x-secondary-button type="button" wire:click="scanWajahFrista"
                                wire:loading.attr="disabled" wire:target="scanWajahFrista"
                                title="Buka FRISTA & masukkan No. Kartu BPJS peserta untuk scan wajah">
                                <span wire:loading.remove wire:target="scanWajahFrista"
                                    class="flex items-center gap-1">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M4 8V6a2 2 0 012-2h2M4 16v2a2 2 0 002 2h2m8-16h2a2 2 0 012 2v2m-4 12h2a2 2 0 002-2v-2M9 10h.01M15 10h.01M9.5 14.5a3.5 3.5 0 005 0" />
                                    </svg>
                                    Scan Wajah
                                </span>
                                <span wire:loading wire:target="scanWajahFrista"
                                    class="flex items-center gap-1">
                                    <x-loading />
                                    Membuka...
                                </span>
                            </x-secondary-button>
                        @endif
                    </div>
                    <div class="flex justify-between gap-3">
                        <x-secondary-button x-on:click="tryClose()">
                            <x-ikon nama="batal" />
                            Batal
                        </x-secondary-button>
                        {{-- Guard sekali-klik: wire:loading.attr="disabled" punya jendela
                             sepersekian detik sebelum atribut terpasang — double-click cepat
                             bisa mengirim save() dua kali (pasien terdaftar ganda). Flag
                             dataset.busy menahan klik kedua sampai request pertama selesai. --}}
                        <x-primary-button x-ref="btnSimpan" class="min-w-[120px]"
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
    <livewire:pages::components.modul-dokumen.bpjs.cetak-sep.cetak-sep wire:key="cetak-sep-rj" />

    {{-- Satu Sehat & iDRG modal embed pindah ke ⚡daftar-rj.blade.php (page level)
         supaya pola konsisten dengan openRekamMedis/openSatuSehat/openIdrg dispatcher
         yang sudah ada di daftar-rj. --}}

</div>

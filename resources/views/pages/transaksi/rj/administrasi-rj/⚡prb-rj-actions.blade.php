<?php
// resources/views/pages/transaksi/rj/administrasi-rj/prb-rj-actions.blade.php
// Program Rujuk Balik (PRB) — Rawat Jalan. Dibuka dari Administrasi RJ bila Status PRB menyala.
// Pola SEP: buka = kerangka formPRB di memori saja (belum menulis DB) → isi data & obat →
// Kirim PRB = (1) simpan node `prb` ke JSON sebagai draft, (2) push ke VClaim, (3) sukses → No. SRB ditulis
// ke node yang sama (SRB tidak boleh yatim). Gagal di BPJS → draft tetap tersimpan, cukup klik Kirim lagi.
// Tampilan: modal penuh, kiri = data & program, kanan = identitas pasien + obat bergaya E-Resep RJ
// (cari → Jml → Signa dd Signa → Enter tambah). Cari obat & kirim/update/hapus = API VClaim.
// Katalog: docs/referensi/bpjs-katalog/vclaim.txt (bagian PRB).

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\BPJS\VclaimTrait;
use App\Support\RacikanEresep;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    #[Locked] // kunci record — tak boleh diubah dari klien
    public ?int $rjNo = null;

    /** Isi node `prb` di datadaftarpolirj_json — terpisah dari dokumen EMR. */
    public array $formPRB = [];

    /** dr_id dokter DPJP terpilih di LOV dokter (pola form SEP) — hanya untuk tampilan LOV, tidak ikut node `prb`. */
    public ?string $drIdDpjp = null;

    /** true bila kunjungan batal (F): hanya lihat & cetak. */
    public bool $isFormLocked = false;

    public array $listObatPRB = [];
    public string $searchObat = '';
    public bool $showObatLov = false;
    /** Baris hasil cari yang disorot (panah atas/bawah, Enter = pilih) — pola LOV obat E-Resep. */
    public int $indeksObatLov = 0;
    /** Kata kunci pencarian terakhir: Enter dengan kata kunci berubah = cari ulang, bukan memilih. */
    public string $kataKunciTerakhir = '';

    /** Obat yang diserahkan apotek kunjungan ini — petunjuk untuk mencari obat generik PRB. */
    public array $obatDiserahkanList = [];

    public array $formObat = [
        'kdObat' => '',
        'namaObat' => '',
        'signa1' => '1',
        'signa2' => '1',
        'jmlObat' => '',
    ];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-prb-rj'];

    public function mount(): void
    {
        $this->registerAreas(['modal-prb-rj']);
    }

    /* ═══════════════════════════════════════
     | OPEN
    ═══════════════════════════════════════ */
    #[On('prb-rj.open')]
    public function open(int $rjNo): void
    {
        $this->resetFormEntry();

        $hdr = DB::table('rstxn_rjhdrs as a')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'a.klaim_id')
            ->where('a.rj_no', $rjNo)
            ->select('a.rj_status', 'a.vno_sep', 'a.reg_no', 'a.dr_id', 'k.klaim_status')
            ->first();

        if (!$hdr) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }
        if (($hdr->klaim_status ?? '') !== 'BPJS') {
            $this->dispatch('toast', type: 'warning', message: 'PRB hanya untuk pasien BPJS.');
            return;
        }

        $data = $this->findDataRJ($rjNo) ?? [];
        if (empty($data['statusPRB']['penanggungJawab']['statusPRB'])) {
            $this->dispatch('toast', type: 'warning', message: 'Status PRB belum dinyalakan dokter di E-Resep.');
            return;
        }

        $noSep = $data['sep']['noSep'] ?? ($hdr->vno_sep ?? '');
        if (empty($noSep)) {
            $this->dispatch('toast', type: 'warning', message: 'Kunjungan ini belum punya SEP. Buat SEP dulu di Daftar RJ.');
            return;
        }

        $this->rjNo = $rjNo;
        $this->isFormLocked = $hdr->rj_status === 'F';
        $this->formPRB = !empty($data['prb']) && is_array($data['prb'])
            ? array_replace($this->prbBawaan($hdr, $data, $noSep), $data['prb'])
            : $this->prbBawaan($hdr, $data, $noSep);
        $this->obatDiserahkanList = $this->ambilObatDiserahkan($rjNo);
        // Dokter di LOV dicari dari kode DPJP tersimpan; kosong/tak dikenal → dokter kunjungan.
        $this->drIdDpjp = (string) (DB::table('rsmst_doctors')->where('kd_dr_bpjs', $this->formPRB['kodeDPJP'] ?: '-')->value('dr_id')
            ?? ($data['drId'] ?? $hdr->dr_id ?? '')) ?: null;

        $this->incrementVersion('modal-prb-rj');
        $this->dispatch('open-modal', name: 'prb-rj-actions');
    }

    public function closeModal(): void
    {
        $this->resetFormEntry();
        $this->dispatch('close-modal', name: 'prb-rj-actions');
    }

    protected function resetFormEntry(): void
    {
        $this->reset(['rjNo', 'formPRB', 'formObat', 'listObatPRB', 'searchObat', 'showObatLov', 'indeksObatLov', 'kataKunciTerakhir', 'obatDiserahkanList', 'isFormLocked', 'drIdDpjp']);
        $this->resetValidation();
        $this->resetVersion();
    }

    /** Isian awal dari SEP, master pasien & dokter. */
    private function prbBawaan(object $hdr, array $data, string $noSep): array
    {
        $pasien = DB::table('rsmst_pasiens')
            ->select('nokartu_bpjs', 'address')
            ->where('reg_no', $hdr->reg_no)
            ->first();

        $drId = $data['drId'] ?? $hdr->dr_id;
        $kodeDPJP = $data['sep']['reqSep']['request']['t_sep']['dpjpLayan']
            ?? (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('kd_dr_bpjs') ?? '');

        return [
            'noSrb' => '',
            'tglSrb' => '',
            'noSep' => $noSep,
            'noKartu' => $data['sep']['reqSep']['request']['t_sep']['noKartu'] ?? ($pasien->nokartu_bpjs ?? ''),
            'alamat' => $pasien->address ?? '',
            'email' => '',
            'programPRB' => '',
            'programPRBNama' => '',
            'kodeDPJP' => (string) $kodeDPJP,
            'kodeDPJPNama' => $data['drDesc'] ?? '',
            'keterangan' => '',
            'saran' => '',
            'obat' => [],
        ];
    }

    /** Obat non-racikan yang diserahkan; hanya nama & qty untuk petunjuk pencarian. */
    private function ambilObatDiserahkan(int $rjNo): array
    {
        $query = DB::table('rstxn_rjobats as a')
            ->join('immst_products as b', 'b.product_id', '=', 'a.product_id')
            ->where('a.rj_no', $rjNo)
            ->orderBy('a.rjobat_dtl')
            ->select(['b.product_name', 'a.qty']);

        if (RacikanEresep::strukturSiap('rstxn_rjobatracikans', 'admin_rjobat_dtl')) {
            $query->whereNotExists(
                fn($subQuery) => $subQuery
                    ->selectRaw('1')
                    ->from('rstxn_rjobatracikans as c')
                    ->whereColumn('c.rj_no', 'a.rj_no')
                    ->whereColumn('c.admin_rjobat_dtl', 'a.rjobat_dtl'),
            );
        }

        return $query->get()
            ->map(fn($row) => ['namaObat' => (string) $row->product_name, 'qty' => (string) (int) $row->qty])
            ->all();
    }

    /* ═══════════════════════════════════════
     | LOV DOKTER DPJP (sama dengan form SEP)
    ═══════════════════════════════════════ */
    #[On('lov.selected.prbRjDpjp')]
    public function pilihDpjp(string $target, array $payload): void
    {
        $kodeBpjs = trim((string) ($payload['kd_dr_bpjs'] ?? ''));
        $this->drIdDpjp = isset($payload['dr_id']) ? (string) $payload['dr_id'] : null;
        $this->formPRB['kodeDPJP'] = $kodeBpjs;
        $this->formPRB['kodeDPJPNama'] = (string) ($payload['dr_name'] ?? '');
        $this->resetValidation('formPRB.kodeDPJP');

        if ($kodeBpjs === '') {
            $this->dispatch('toast', type: 'warning', message: 'Dokter ini belum punya Kode DPJP BPJS di Master Dokter. Lengkapi dulu atau pilih dokter lain.');
        }
    }

    #[On('lov.cleared.prbRjDpjp')]
    public function hapusDpjp(): void
    {
        $this->drIdDpjp = null;
        $this->formPRB['kodeDPJP'] = '';
        $this->formPRB['kodeDPJPNama'] = '';
    }

    /* ═══════════════════════════════════════
     | OBAT — Tambah / Hapus
    ═══════════════════════════════════════ */
    public function tambahObat(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        if (empty($this->formObat['kdObat'])) {
            $this->dispatch('toast', type: 'warning', message: 'Pilih obat dari hasil pencarian BPJS dulu.');
            return;
        }
        if (empty($this->formObat['jmlObat']) || empty($this->formObat['signa1']) || empty($this->formObat['signa2'])) {
            $this->dispatch('toast', type: 'warning', message: 'Signa dan jumlah obat wajib diisi.');
            return;
        }

        $this->formPRB['obat'][] = [
            'kdObat' => $this->formObat['kdObat'],
            'namaObat' => $this->formObat['namaObat'],
            'signa1' => $this->formObat['signa1'],
            'signa2' => $this->formObat['signa2'],
            'jmlObat' => $this->formObat['jmlObat'],
        ];

        $this->resetFormObat();
    }

    /** Batalkan obat yang sedang diisi (tombol hapus draft baris isian, seperti E-Resep). */
    public function resetFormObat(): void
    {
        $this->formObat = ['kdObat' => '', 'namaObat' => '', 'signa1' => '1', 'signa2' => '1', 'jmlObat' => ''];
        $this->searchObat = '';
        $this->tutupLovObat();
        $this->incrementVersion('modal-prb-rj');
    }

    public function hapusObat(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }
        unset($this->formPRB['obat'][$index]);
        $this->formPRB['obat'] = array_values($this->formPRB['obat']);
        $this->incrementVersion('modal-prb-rj');
    }

    /* ═══════════════════════════════════════
     | REFERENSI BPJS
    ═══════════════════════════════════════ */
    public function cariObatPRB(): void
    {
        $keyword = trim($this->searchObat);
        if (mb_strlen($keyword) < 3) {
            $this->dispatch('toast', type: 'warning', message: 'Kata kunci obat minimal 3 huruf.');
            return;
        }

        try {
            $response = VclaimTrait::ref_obat_prb($keyword)->getOriginalContent();
            $code = $response['metadata']['code'] ?? 500;

            if ($code == 200) {
                $this->listObatPRB = $response['response']['list'] ?? [];
                $this->showObatLov = true;
                $this->indeksObatLov = 0;
                $this->kataKunciTerakhir = $keyword;
                if (empty($this->listObatPRB)) {
                    $this->dispatch('toast', type: 'warning', message: 'Obat generik PRB tidak ditemukan.');
                }
            } else {
                $this->listObatPRB = [];
                $this->dispatch('toast', type: 'warning', message: 'Cari obat PRB: ' . $this->pesanBpjs($response));
            }
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Cari obat PRB: ' . $e->getMessage());
        }

        $this->incrementVersion('modal-prb-rj');
    }

    /** Klik obat yang diserahkan → cari generiknya di BPJS, jumlah diisi dari qty. */
    public function cariDariObatDiserahkan(int $index): void
    {
        $obat = $this->obatDiserahkanList[$index] ?? null;
        if (!$obat) {
            return;
        }

        // Nama dagang/sediaan → kata pertama sebagai kata kunci generik (mis. "AMLODIPINE 10 MG" → "AMLODIPINE").
        $kataPertama = preg_split('/[^A-Za-z]+/', $obat['namaObat'], -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
        $this->searchObat = $kataPertama;
        $this->formObat['jmlObat'] = $obat['qty'];
        $this->cariObatPRB();
    }

    /** Enter di kotak cari: daftar terbuka & kata kunci sama → pilih yang disorot; selain itu cari ke BPJS. */
    public function enterCariObat(): void
    {
        if ($this->showObatLov && !empty($this->listObatPRB) && trim($this->searchObat) === $this->kataKunciTerakhir) {
            $this->pilihObat($this->indeksObatLov);
            return;
        }
        $this->cariObatPRB();
    }

    public function obatLovBerikut(): void
    {
        if ($this->showObatLov && $this->indeksObatLov < count($this->listObatPRB) - 1) {
            $this->indeksObatLov++;
        }
    }

    public function obatLovSebelum(): void
    {
        if ($this->showObatLov && $this->indeksObatLov > 0) {
            $this->indeksObatLov--;
        }
    }

    public function tutupLovObat(): void
    {
        $this->showObatLov = false;
        $this->listObatPRB = [];
        $this->indeksObatLov = 0;
    }

    public function pilihObat(int $index): void
    {
        $obat = $this->listObatPRB[$index] ?? null;
        if (!$obat) {
            return;
        }

        $this->formObat['kdObat'] = $obat['kode'] ?? '';
        $this->formObat['namaObat'] = $obat['nama'] ?? '';
        $this->tutupLovObat();

        $this->incrementVersion('modal-prb-rj');
    }

    /* ═══════════════════════════════════════
     | VALIDATION
    ═══════════════════════════════════════ */
    protected function rules(): array
    {
        return [
            'formPRB.noSep' => 'required',
            'formPRB.noKartu' => 'required',
            'formPRB.alamat' => 'required',
            'formPRB.email' => 'nullable|email',
            'formPRB.programPRB' => 'required',
            'formPRB.kodeDPJP' => 'required',
            'formPRB.keterangan' => 'required',
            'formPRB.saran' => 'required',
            'formPRB.obat' => 'required|array|min:1',
        ];
    }

    protected function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'formPRB.programPRB.required' => ':attribute wajib dipilih.',
            'formPRB.email.email' => ':attribute tidak valid.',
            'formPRB.obat.required' => 'Tambahkan minimal satu obat PRB.',
            'formPRB.obat.min' => 'Tambahkan minimal satu obat PRB.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formPRB.noSep' => 'No. SEP',
            'formPRB.noKartu' => 'No. Kartu BPJS',
            'formPRB.alamat' => 'Alamat',
            'formPRB.email' => 'Email',
            'formPRB.programPRB' => 'Program PRB',
            'formPRB.kodeDPJP' => 'Kode DPJP',
            'formPRB.keterangan' => 'Keterangan',
            'formPRB.saran' => 'Saran dokter',
            'formPRB.obat' => 'Obat PRB',
        ];
    }

    /* ═══════════════════════════════════════
     | KIRIM ke BPJS (insert / update)
    ═══════════════════════════════════════ */
    public function save(): void
    {
        if ($this->isFormLocked || !$this->rjNo) {
            $this->dispatch('toast', type: 'error', message: 'Form PRB hanya bisa dilihat.');
            return;
        }

        if (!empty($this->formObat['kdObat'])) {
            $this->dispatch('toast', type: 'warning', message: 'Ada obat yang sudah dipilih tapi belum ditambahkan ke daftar. Tekan Enter di kolom Signa terakhir atau hapus isiannya dulu.');
            return;
        }

        $this->validate();

        $isUpdate = !empty($this->formPRB['noSrb']);
        $this->formPRB['programPRBNama'] = $this->namaProgramPRB((string) $this->formPRB['programPRB']);

        // (1) Simpan isian ke JSON dulu (pola SEP: reqSep tersimpan sebelum push) — gagal simpan = jangan push.
        if (!$this->simpanNodePrb('', false)) {
            return;
        }

        // (2) Push ke BPJS. Gagal → draft sudah aman di JSON, petugas cukup klik Kirim lagi.
        $permintaan = array_merge($this->formPRB, ['user' => $this->userBpjs()]);

        try {
            $response = $isUpdate
                ? VclaimTrait::prb_update($permintaan)->getOriginalContent()
                : VclaimTrait::prb_insert($permintaan)->getOriginalContent();
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Kirim PRB gagal: ' . $e->getMessage() . ' Data sudah tersimpan, klik Kirim lagi.', duration: 8000);
            return;
        }

        $code = $response['metadata']['code'] ?? 0;
        $label = $isUpdate ? 'Update PRB' : 'Insert PRB';

        if ($code != 200) {
            $this->dispatch('toast', type: 'error', message: "{$label} gagal: " . $this->pesanBpjs($response) . ' Data sudah tersimpan, perbaiki lalu klik Kirim lagi.', duration: 8000);
            return;
        }

        // (3) Sukses → No. SRB & respons ditulis ke node `prb` yang sama.
        if (!$isUpdate) {
            $hasil = $response['response'] ?? [];
            $this->formPRB['noSrb'] = $this->ambilNoSrb($hasil);
            $this->formPRB['tglSrb'] = (is_array($hasil) ? ($hasil['tglSRB'] ?? $hasil['prb']['tglSRB'] ?? null) : null)
                ?? Carbon::now(config('app.timezone'))->format('Y-m-d');
            $this->formPRB['resPrb'] = $hasil;

            if (empty($this->formPRB['noSrb'])) {
                // SRB mungkin terbit tapi bentuk respons tak dikenal — simpan respons apa adanya untuk ditelusuri.
                $this->simpanNodePrb('Insert PRB — respons tanpa No. SRB');
                $this->dispatch('toast', type: 'warning', message: 'BPJS menjawab sukses tapi No. SRB tidak terbaca. Cek di VClaim sebelum mengirim ulang.', duration: 10000);
                return;
            }
        }

        $this->simpanNodePrb(($isUpdate ? 'Update' : 'Buat') . ' PRB — SRB ' . $this->formPRB['noSrb'] . ', program ' . trim($this->formPRB['programPRB']));
        $this->dispatch('toast', type: 'success', message: "{$label} berhasil: SRB {$this->formPRB['noSrb']}");
    }

    /**
     * Program PRB = referensi/diagnosaprb katalog VClaim (9 kode tetap). Sengaja TIDAK diambil dari API saat
     * modal dibuka: panggilan sinkron itu (timeout 8 dtk) membuat tombol PRB BPJS lama terbuka.
     */
    private const PROGRAM_PRB_BAWAAN = [
        '01' => 'Diabetes Mellitus', '02' => 'Hypertensi', '03' => 'Asthma', '04' => 'Penyakit Jantung',
        '05' => 'PPOK (Penyakit Paru Obstruktif Kronik)', '06' => 'Schizophrenia', '07' => 'Stroke',
        '08' => 'Epilepsi', '09' => 'Systemic Lupus Erythematosus',
    ];

    public function namaProgramPRB(string $kode): string
    {
        return self::PROGRAM_PRB_BAWAAN[trim($kode)] ?? '';
    }

    public function daftarProgramPRB(): array
    {
        return self::PROGRAM_PRB_BAWAAN;
    }

    /** 408 dari trait = koneksi ke BPJS gagal (timeout/putus); pesan cURL mentah terlalu panjang untuk toast. */
    private function pesanBpjs(array $response): string
    {
        $code = $response['metadata']['code'] ?? 0;
        if ($code == 408) {
            return 'BPJS tidak bisa dihubungi (koneksi timeout). Coba lagi beberapa saat.';
        }

        return "({$code}) " . ($response['metadata']['message'] ?? '-');
    }

    /** Respons insert PRB tidak tercantum di katalog; terima beberapa bentuk yang mungkin. */
    private function ambilNoSrb(mixed $hasil): string
    {
        if (is_scalar($hasil)) {
            return trim((string) $hasil);
        }
        if (!is_array($hasil)) {
            return '';
        }

        return trim((string) ($hasil['noSRB'] ?? $hasil['noSrb'] ?? $hasil['prb']['noSRB'] ?? ''));
    }

    /* ═══════════════════════════════════════
     | HAPUS PRB di BPJS
    ═══════════════════════════════════════ */
    public function hapusPRB(): void
    {
        if ($this->isFormLocked || empty($this->formPRB['noSrb'])) {
            $this->dispatch('toast', type: 'error', message: 'Tidak ada SRB untuk dihapus.');
            return;
        }

        try {
            $response = VclaimTrait::prb_delete([
                'noSrb' => $this->formPRB['noSrb'],
                'noSep' => $this->formPRB['noSep'],
                'user' => $this->userBpjs(),
            ])->getOriginalContent();
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Hapus PRB gagal: ' . $e->getMessage());
            return;
        }

        if (($response['metadata']['code'] ?? 500) != 200) {
            $this->dispatch('toast', type: 'error', message: 'Hapus PRB gagal: ' . $this->pesanBpjs($response));
            return;
        }

        $srbDihapus = $this->formPRB['noSrb'];
        $this->formPRB['noSrb'] = '';
        $this->formPRB['tglSrb'] = '';
        unset($this->formPRB['resPrb']);
        $this->simpanNodePrb('Hapus PRB — SRB ' . $srbDihapus);

        $this->dispatch('toast', type: 'success', message: "SRB {$srbDihapus} dihapus di BPJS.");
    }

    /**
     * Tulis node `prb` dalam transaksi kecil: baca fresh lalu timpa hanya key `prb`
     * (jangan replace penuh dokumen — field lain bisa sedang diubah layar lain).
     * $logAksi kosong = simpan draft sebelum push, tanpa log. $sudahDiBpjs = perubahan sudah terjadi di BPJS
     * (pesan gagal menyebut No. SRB supaya bisa dicatat manual). Kembali true bila tersimpan.
     */
    private function simpanNodePrb(string $logAksi, bool $sudahDiBpjs = true): bool
    {
        try {
            DB::transaction(function () use ($logAksi) {
                $this->lockRJRow($this->rjNo);
                $data = $this->findDataRJ($this->rjNo) ?? [];
                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan.');
                }
                $data['prb'] = $this->formPRB;
                $this->updateJsonRJ($this->rjNo, $data);
                if ($logAksi !== '') {
                    $this->appendAdminLogRJ((int) $this->rjNo, $logAksi, 'MR');
                }
            });
            $this->incrementVersion('modal-prb-rj');
            $this->dispatch('prb-rj.tersimpan', rjNo: $this->rjNo);
            return true;
        } catch (\Throwable $e) {
            $pesan = $sudahDiBpjs
                ? 'Perubahan PRB sudah di BPJS (SRB ' . ($this->formPRB['noSrb'] ?: '-') . ') tapi GAGAL tercatat di SIRUS: ' . $e->getMessage() . ' — ulangi tanpa menutup form.'
                : 'Data PRB gagal disimpan, belum dikirim ke BPJS: ' . $e->getMessage();
            $this->dispatch('toast', type: 'error', message: $pesan, duration: 10000);
            return false;
        }
    }

    private function userBpjs(): string
    {
        return mb_substr((string) (auth()->user()->myuser_name ?? 'sirus App'), 0, 30);
    }

    /* ═══════════════════════════════════════
     | CETAK SRB
    ═══════════════════════════════════════ */
    public function cetakPRB(): void
    {
        if (empty($this->rjNo) || empty($this->formPRB['noSrb'])) {
            $this->dispatch('toast', type: 'error', message: 'SRB belum terbit, belum bisa dicetak.');
            return;
        }
        $this->dispatch('cetak-prb-rj.open', rjNo: (string) $this->rjNo);
    }
};
?>

<div>
    <x-modal name="prb-rj-actions" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full" x-data="{ tryClose() { $wire.closeModal() } }"
            wire:key="{{ $this->renderKey('modal-prb-rj', [$rjNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Program Rujuk Balik (PRB) BPJS" jalur="RJ" :readOnly="$isFormLocked"
                ikon="M9 15L3 9m0 0l6-6M3 9h12a6 6 0 010 12h-3">
                Daftarkan pasien PRB ke BPJS langsung dari SIRUS (tanpa membuka VClaim web), lalu cetak Surat Rujuk Balik.
                <x-slot:badge>
                    @if (!empty($formPRB['noSrb']))
                        <x-badge variant="success">SRB: {{ $formPRB['noSrb'] }}</x-badge>
                    @elseif ($rjNo)
                        <x-badge variant="warning">Belum dikirim ke BPJS</x-badge>
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            @if ($rjNo)
                {{-- ISI: kiri data & program (penuh dari atas), kanan identitas pasien di atas + obat di bawah --}}
                <div class="grid flex-1 grid-cols-1 gap-4 px-6 py-4 lg:grid-cols-12">

                    {{-- ══ KIRI: Data Pasien & Program PRB ══ --}}
                    <div class="space-y-4 lg:col-span-4">
                        <div class="p-4 space-y-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <h3 class="text-base font-semibold text-ink dark:text-gray-100">Data Pasien &amp; Program PRB</h3>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label value="No. SEP" class="mb-1" />
                                    <x-text-input wire:model="formPRB.noSep" :disabled="true" />
                                </div>
                                <div>
                                    <x-input-label value="No. Kartu BPJS" :required="true" class="mb-1" />
                                    <x-text-input wire:model="formPRB.noKartu" :disabled="$isFormLocked || !empty($formPRB['noSrb'])"
                                        :error="$errors->has('formPRB.noKartu')" />
                                    <x-input-error :messages="$errors->get('formPRB.noKartu')" class="mt-1" />
                                </div>
                            </div>

                            <div>
                                <x-input-label value="Program PRB" :required="true" class="mb-1" />
                                {{-- Program tidak ikut PRB/Update di katalog → dikunci setelah SRB terbit --}}
                                <x-select-input wire:model="formPRB.programPRB"
                                    :disabled="$isFormLocked || !empty($formPRB['noSrb'])" :error="$errors->has('formPRB.programPRB')">
                                    <option value="">-- Pilih Program PRB --</option>
                                    @foreach ($this->daftarProgramPRB() as $kodeProgram => $namaProgram)
                                        <option value="{{ $kodeProgram }}">{{ $kodeProgram . ' - ' . $namaProgram }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('formPRB.programPRB')" class="mt-1" />
                            </div>

                            {{-- DPJP lewat LOV dokter (sama dengan form SEP); kode DPJP = kd_dr_bpjs dokter terpilih --}}
                            <div>
                                <livewire:lov.dokter.lov-dokter label="DPJP Pemberi Rujuk Balik *" target="prbRjDpjp"
                                    :initialDrId="$drIdDpjp" :disabled="$isFormLocked" wire:key="{{ $this->renderKey('modal-prb-rj', ['lov-dpjp', $rjNo]) }}" />
                                @if (!empty($formPRB['kodeDPJP']))
                                    <p class="mt-1 text-xs text-muted-soft">
                                        Kode DPJP: <span class="font-mono font-semibold">{{ $formPRB['kodeDPJP'] }}</span>
                                    </p>
                                @endif
                                <x-input-error :messages="$errors->get('formPRB.kodeDPJP')" class="mt-1" />
                            </div>

                            {{-- Email (tidak wajib di katalog PRB) sengaja tidak ditampilkan; formPRB.email tetap dikirim kosong --}}
                            {{-- Alamat · Keterangan · Saran sebaris --}}
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <x-input-label value="Alamat" :required="true" class="mb-1" />
                                    <x-text-input wire:model="formPRB.alamat" :disabled="$isFormLocked" :error="$errors->has('formPRB.alamat')" />
                                    <x-input-error :messages="$errors->get('formPRB.alamat')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Keterangan" :required="true" class="mb-1" />
                                    <x-text-input wire:model="formPRB.keterangan" :disabled="$isFormLocked" placeholder="Keterangan kondisi pasien"
                                        :error="$errors->has('formPRB.keterangan')" />
                                    <x-input-error :messages="$errors->get('formPRB.keterangan')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Saran Dokter" :required="true" class="mb-1" />
                                    <x-text-input wire:model="formPRB.saran" :disabled="$isFormLocked" placeholder="Saran dokter pemberi rujuk balik"
                                        :error="$errors->has('formPRB.saran')" />
                                    <x-input-error :messages="$errors->get('formPRB.saran')" class="mt-1" />
                                </div>
                            </div>

                            {{-- Obat yang diserahkan apotek kunjungan ini: klik = cari generiknya di BPJS (panel kanan), jumlah ikut terisi --}}
                            @if (!$isFormLocked && !empty($obatDiserahkanList))
                                <div class="border rounded-lg border-hairline dark:border-gray-700">
                                    <div class="px-3 py-2 text-sm font-semibold tracking-wide uppercase border-b text-muted bg-surface-soft border-hairline rounded-t-lg dark:bg-gray-800 dark:border-gray-700 dark:text-gray-300">
                                        Obat dari apotek
                                    </div>
                                    {{-- Tinggi dibatasi ±4 baris; lebih dari itu digulir, judul tetap terlihat --}}
                                    <ul class="overflow-y-auto divide-y max-h-48 divide-hairline dark:divide-gray-700">
                                        @foreach ($obatDiserahkanList as $indeksDiserahkan => $obatDiserahkan)
                                            <li>
                                                <button type="button" wire:click="cariDariObatDiserahkan({{ $indeksDiserahkan }})"
                                                    title="Cari generiknya di referensi BPJS (jumlah {{ $obatDiserahkan['qty'] }} ikut terisi)"
                                                    class="flex items-center w-full gap-2 px-3 py-2 text-base text-left transition-colors hover:bg-brand-lime/10 dark:hover:bg-brand-lime/20">
                                                    <x-ikon nama="cari" ukuran="w-4 h-4" class="shrink-0 text-muted" />
                                                    <span class="flex-1 min-w-0 truncate text-ink dark:text-gray-100">{{ $obatDiserahkan['namaObat'] }}</span>
                                                    <span class="font-mono text-sm shrink-0 text-muted">{{ $obatDiserahkan['qty'] }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- ══ KANAN: identitas pasien di atas, Obat PRB (pola E-Resep RJ) di bawah ══ --}}
                    <div class="space-y-4 lg:col-span-8">
                        <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                            wire:key="{{ $this->renderKey('modal-prb-rj', ['display-pasien', $rjNo]) }}" />

                        <div class="p-4 space-y-3 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-100">Obat PRB</h3>
                                <span class="text-sm text-muted dark:text-gray-400">{{ count($formPRB['obat'] ?? []) }} obat</span>
                            </div>

                            @if (!$isFormLocked)
                                <div class="p-2 rounded-lg bg-surface-soft dark:bg-gray-800/60">
                                    <div class="px-2">
                                        @if (empty($formObat['kdObat']))
                                            {{-- Cari obat generik PRB (API VClaim referensi/obatprb) — Enter cari, panah pilih, Enter ambil --}}
                                            <div class="mt-2" x-on:click.outside="$wire.showObatLov && $wire.tutupLovObat()">
                                                <x-input-label for="prb-cari-obat" value="Nama Obat (generik PRB)" />
                                                <div class="relative mt-1">
                                                    <x-text-input id="prb-cari-obat" wire:model="searchObat"
                                                        placeholder="Ketik nama obat generik (min 3 huruf), tekan Enter..."
                                                        wire:keydown.enter.prevent="enterCariObat"
                                                        wire:keydown.arrow-down.prevent="obatLovBerikut"
                                                        wire:keydown.arrow-up.prevent="obatLovSebelum"
                                                        wire:keydown.escape.prevent="tutupLovObat" />
                                                    <span wire:loading wire:target="enterCariObat,cariObatPRB,cariDariObatDiserahkan"
                                                        class="absolute -translate-y-1/2 right-3 top-1/2"><x-loading class="w-4 h-4" /></span>

                                                    @if ($showObatLov && !empty($listObatPRB))
                                                        <div wire:ignore.self x-anchor.fixed.bottom-start.offset.8="$el.parentElement" x-melayang.lebar.daftar
                                                            class="z-50 overflow-hidden bg-white border border-gray-200 shadow-lg rounded-xl dark:bg-gray-900 dark:border-gray-700">
                                                            <ul class="overflow-y-auto divide-y divide-gray-100 max-h-72 dark:divide-gray-800">
                                                                @foreach ($listObatPRB as $indeksReferensi => $obatReferensi)
                                                                    <li wire:key="prb-lov-obat-{{ $indeksReferensi }}">
                                                                        <x-lov.item wire:click="pilihObat({{ $indeksReferensi }})" :active="$indeksReferensi === $indeksObatLov">
                                                                            <div class="font-semibold text-gray-900 dark:text-gray-100">{{ $obatReferensi['nama'] ?? '-' }}</div>
                                                                            <div class="text-xs text-gray-500 dark:text-gray-400">Kode BPJS {{ $obatReferensi['kode'] ?? '-' }}</div>
                                                                        </x-lov.item>
                                                                    </li>
                                                                @endforeach
                                                            </ul>
                                                        </div>
                                                    @endif
                                                </div>
                                            </div>
                                        @else
                                            {{-- Baris isian obat terpilih: Jml → Signa dd Signa → Enter tambah (sama dengan E-Resep) --}}
                                            <div class="flex items-end w-full gap-1 mt-2">
                                                <div class="flex-[3]">
                                                    <x-input-label for="prb-formObat-nama" value="Nama Obat" :required="true" />
                                                    <x-text-input id="prb-formObat-nama" class="w-full mt-1" :disabled="true"
                                                        :value="$formObat['namaObat'] . ' (' . $formObat['kdObat'] . ')'" />
                                                </div>
                                                <div class="flex-[1]">
                                                    <x-input-label for="prb-formObat-jml" value="Jml" :required="true" />
                                                    <x-text-input id="prb-formObat-jml" placeholder="Jml" class="w-full mt-1"
                                                        wire:model="formObat.jmlObat" x-ref="jml"
                                                        x-init="$nextTick(() => $el.focus())" x-on:keydown.enter.prevent="$refs.signa1.focus()" />
                                                </div>
                                                <div class="flex-[1]">
                                                    <x-input-label for="prb-formObat-signa1" value="Signa" :required="true" />
                                                    <x-text-input id="prb-formObat-signa1" placeholder="Signa1" class="w-full mt-1"
                                                        wire:model="formObat.signa1" x-ref="signa1"
                                                        x-on:keydown.enter.prevent="$refs.signa2.focus()" />
                                                </div>
                                                <div class="pb-2 shrink-0"><span class="text-sm">dd</span></div>
                                                <div class="flex-[1]">
                                                    <x-input-label for="prb-formObat-signa2" value="*" />
                                                    <x-text-input id="prb-formObat-signa2" placeholder="Signa2" class="w-full mt-1"
                                                        wire:model="formObat.signa2" x-ref="signa2"
                                                        x-on:keydown.enter.prevent="$wire.tambahObat().then(() => $nextTick(() => document.getElementById('prb-cari-obat')?.focus()))" />
                                                </div>
                                                <div class="shrink-0">
                                                    <x-input-label value="" />
                                                    <x-secondary-button type="button" wire:click.prevent="resetFormObat" title="Batal — kosongkan obat yang sedang diisi"
                                                        class="mt-1">
                                                        <x-ikon nama="batal" ukuran="w-5 h-5" />
                                                    </x-secondary-button>
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endif

                            {{-- Tabel obat PRB (bisa diubah langsung seperti tabel E-Resep) --}}
                            @php
                                $kolomObat = $isFormLocked
                                    ? ['Obat', 'Jumlah' => 'text-center w-28', 'Signa' => 'text-center']
                                    : ['Obat', 'Jumlah' => 'text-center w-28', 'Signa' => 'text-center', 'Aksi' => 'text-center w-20'];
                            @endphp
                            <x-modul-dokumen.tabel-daftar :kolom="$kolomObat">
                                @forelse ($formPRB['obat'] ?? [] as $indeksObat => $obat)
                                    <tbody wire:key="prb-obat-{{ $indeksObat }}">
                                        <tr class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/40">
                                            <td class="px-4 py-3">
                                                <div class="text-base font-semibold text-ink dark:text-gray-100">{{ $obat['namaObat'] ?: '-' }}</div>
                                                <div class="font-mono text-sm text-muted">{{ $obat['kdObat'] ?? '' }}</div>
                                            </td>
                                            <td class="px-4 py-3">
                                                <x-text-input placeholder="Jml" :disabled="$isFormLocked" class="text-center"
                                                    wire:model="formPRB.obat.{{ $indeksObat }}.jmlObat" />
                                            </td>
                                            <td class="px-4 py-3">
                                                <div class="flex items-center justify-center gap-1">
                                                    <div class="w-16 shrink-0">
                                                        <x-text-input placeholder="Signa1" :disabled="$isFormLocked" class="text-center"
                                                            wire:model="formPRB.obat.{{ $indeksObat }}.signa1" />
                                                    </div>
                                                    <span class="text-sm text-muted shrink-0">dd</span>
                                                    <div class="w-16 shrink-0">
                                                        <x-text-input placeholder="Signa2" :disabled="$isFormLocked" class="text-center"
                                                            wire:model="formPRB.obat.{{ $indeksObat }}.signa2" />
                                                    </div>
                                                </div>
                                            </td>
                                            @if (!$isFormLocked)
                                                <td class="px-4 py-3 text-center">
                                                    <x-hapus-button wire:click.prevent="hapusObat({{ $indeksObat }})" confirm="Hapus obat ini?" title="Hapus obat" />
                                                </td>
                                            @endif
                                        </tr>
                                    </tbody>
                                @empty
                                    <x-modul-dokumen.baris-kosong :kolom="count($kolomObat)" pesan="Belum ada obat PRB. Cari obat generik di atas." />
                                @endforelse
                            </x-modul-dokumen.tabel-daftar>
                            <x-input-error :messages="$errors->get('formPRB.obat')" class="mt-1" />
                        </div>
                    </div>
                </div>

                {{-- FOOTER — gaya x-modul-dokumen.footer, ditulis di sini karena butuh tiga kelompok (UX user, cegah salah klik):
                       [Hapus PRB · ⓘ status SRB]        [Cetak SRB]        [Tutup · Kirim/Update PRB]
                     Kiri & kanan flex-1 sama lebar → Cetak tepat di tengah, jauh dari Hapus maupun Kirim. --}}
                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="flex items-center flex-1 min-w-0 gap-3">
                            @if (!empty($formPRB['noSrb']) && !$isFormLocked)
                                <x-confirm-button variant="danger" action="hapusPRB()" title="Hapus PRB"
                                    message="Hapus SRB {{ $formPRB['noSrb'] }} di BPJS? Pasien keluar dari daftar PRB."
                                    confirmText="Ya, hapus" cancelText="Batal">
                                    <x-ikon nama="hapus" /> Hapus PRB
                                </x-confirm-button>
                            @endif
                            <p class="flex items-center gap-1.5 text-sm text-muted dark:text-gray-400">
                                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                @if (!empty($formPRB['noSrb']))
                                    <span>SRB <b class="font-mono text-ink dark:text-gray-100">{{ $formPRB['noSrb'] }}</b>
                                        terbit {{ $formPRB['tglSrb'] ?: '-' }}{{ $isFormLocked ? ' — mode lihat, data terkunci.' : '' }}</span>
                                @elseif ($isFormLocked)
                                    <span>Mode lihat — data terkunci, SRB belum terbit.</span>
                                @else
                                    <span>SRB belum terbit. Lengkapi data &amp; obat, lalu Kirim PRB ke BPJS.</span>
                                @endif
                            </p>
                        </div>

                        <div class="shrink-0">
                            @if (!empty($formPRB['noSrb']))
                                <x-cetak-button wire:click="cetakPRB" label="Cetak SRB" />
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center justify-end flex-1 gap-3">
                            <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>

                            @if (!$isFormLocked)
                                <x-primary-button wire:click.prevent="save" wire:loading.attr="disabled" wire:target="save"
                                    class="gap-2 min-w-[160px] justify-center">
                                    <span wire:loading.remove wire:target="save" class="flex items-center gap-1.5">
                                        <x-ikon nama="kirim" ukuran="w-5 h-5" />
                                        {{ !empty($formPRB['noSrb']) ? 'Update PRB ke BPJS' : 'Kirim PRB ke BPJS' }}
                                    </span>
                                    <span wire:loading wire:target="save"><x-loading class="w-4 h-4" /> Mengirim...</span>
                                </x-primary-button>
                            @endif
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </x-modal>

    <livewire:pages::components.modul-dokumen.bpjs.cetak-prb.cetak-prb wire:key="cetak-prb-rj" />
</div>

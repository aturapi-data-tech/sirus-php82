<?php
// resources/views/pages/transaksi/ri/emr-ri/pemeriksaan-ri/penunjang/alat/rm-pemeriksaan-alat-ri.blade.php
//
// Dokter memilih NAMA ALAT dari Master Alat PACS (alat aktif; RJ disaring poli), lalu pemeriksaan milik alat itu. Template bacaan
// ikut pemeriksaannya; petunjuk pengetikan nomor (DICOM atau FTP) ikut alatnya.
// Pemeriksaan dengan alat yang dikerjakan dan dibaca dokter poli sendiri (USG kandungan, dst.).
// Alur: pilih alat & pemeriksaan -> nomor A1001 tampil -> dokter mengetik nomor itu di alat (Accession Number) ->
// gambar dikirim alat ke Orthanc -> Cek Gambar -> Lihat -> bacaan -> TTD-E & Kunci.
// Bacaan = Tgl Bacaan + Dokter Pembaca + Hasil Bacaan teks bebas (TinyMCE), sama seperti bacaan radiologi, supaya berlaku untuk alat apa pun.
// Penyimpanan meniru kolom radiologi, tiap nilai di kuncinya sendiri:
//   order  {oleh, kode, waktu, drPengirimId, drPengirim}   ~ dr_pengirim (dokter kunjungan saat nomor dibuat)
//   bacaan {tgl, hasil, drId, drName, ttd{nama,kode,waktu}} ~ tgl_bacaan, hasil_bacaan, dr_radiologi_id, dr_radiologi,
//          ttd_petugas_* (yang menekan TTD-E; bila bukan dokter pembaca = diwakilkan). Entri lama tanpa drId → pakai ttd.
// TTD-E: dokter (kode user = dr_id dokter aktif di master dokter, spesialisasi apa pun) cukup klik TTD-E & Kunci atas nama
// dirinya; perwakilan (Gate ri.dokumen.ttdPerwakilan, manager ke atas, bukan dokter) memilih dokter yang diwakili lewat LOV dokter.
// Pengirim & pembaca sengaja lepas: mis. pengirim dokter umum UGD, pembaca SpOG.
// Data: JSON kunjungan, kunci pemeriksaanAlat. Aturan & nomor: App\Support\Pacs\PemeriksaanAlat.
// Nama method mengikuti pola Observasi RI: formEntryAlat + addPemeriksaanAlat/removePemeriksaanAlat (susunEntri),
// bacaan: saveDraft + ttdDokter + bukaKunci -> persistEntry -> afterSave. Tanpa akhiran Rj/Ugd/Ri: versi UGD & RI
// adalah salinan file ini dengan trait & nomor kunjungan masing-masing.

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\Pacs\AlatPacs;
use App\Support\Pacs\BerkasAlat;
use App\Support\Pacs\PemeriksaanAlat;
use App\Services\SatuSehat\AntreanSatuSehat;

new class extends Component {
    use WithValidationToastTrait, EmrRITrait;

    #[Locked]
    public ?string $riHdrNo = null;
    public bool $disabled = false;

    public array $daftarPemeriksaanAlat = [];
    #[Locked]
    public string $poliId = '';
    #[Locked]
    public string $regNo = '';
    #[Locked]
    public string $regName = '';

    // Modal pilih pemeriksaan (form utama: rules()) — pola formEntry Observasi RI
    public array $formEntryAlat = ['alatId' => '', 'pemeriksaanId' => '', 'klinis' => ''];

    // Modal nomor
    public string $nomorTampil = '';

    // Modal bacaan (pola bacaan radiologi)
    #[Locked]
    public string $nomorBaca = '';
    public string $tglBacaan = '';
    public string $dokterPembacaId = '';
    public string $dokterPembacaName = '';
    public int $versiLovPerwakilan = 0;
    public string $hasilBacaan = '';
    public bool $bacaanTerkunci = false;

    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo;
        $this->disabled = $disabled;
        if (filled($this->riHdrNo)) {
            $this->muatDariDokumen($this->findDataRI($this->riHdrNo));
        }
    }

    private function muatDariDokumen(array $data): void
    {
        $this->poliId = (string) ($data['poliId'] ?? '');
        $this->regNo = (string) ($data['regNo'] ?? '');
        $this->regName = (string) ($data['regName'] ?? '');
        $this->daftarPemeriksaanAlat = array_values(array_filter((array) ($data['pemeriksaanAlat'] ?? []), fn($entri) => empty($entri['batal'])));
    }

    private function findEntri(string $nomor): ?array
    {
        return collect($this->daftarPemeriksaanAlat)->firstWhere('nomor', $nomor);
    }

    /** true + toast bila kunjungan sudah tidak boleh diubah. Mengikuti erm_status, bukan ri_status seperti Lab & Radiologi: boleh ditambah sesudah pasien pulang. */
    private function tolakBilaTerkunci(): bool
    {
        $alasan = match (true) {
            $this->disabled => 'Form terkunci.',
            $this->checkEmrRIStatus($this->riHdrNo) => 'EMR kunjungan ini sudah dikunci.',
            default => null,
        };
        if ($alasan) {
            $this->dispatch('toast', type: 'warning', message: $alasan);
        }

        return $alasan !== null;
    }

    protected function rules(): array
    {
        return [
            'formEntryAlat.alatId' => ['required', Rule::in(PemeriksaanAlat::pilihanUntuk('RI', $this->poliId)->keys()->all())],
            'formEntryAlat.pemeriksaanId' => ['required', Rule::in(AlatPacs::pemeriksaanDariAlat((int) ($this->formEntryAlat['alatId'] ?? 0))->keys()->all())],
            'formEntryAlat.klinis' => ['required', 'string', 'max:500'],
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryAlat.alatId.required' => ':attribute wajib dipilih.',
            'formEntryAlat.alatId.in' => ':attribute tidak tersedia untuk kunjungan ini.',
            'formEntryAlat.pemeriksaanId.required' => ':attribute wajib dipilih.',
            'formEntryAlat.pemeriksaanId.in' => ':attribute tidak ada di alat ini.',
            'formEntryAlat.klinis.required' => ':attribute wajib diisi.',
            'formEntryAlat.klinis.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return ['formEntryAlat.alatId' => 'Alat', 'formEntryAlat.pemeriksaanId' => 'Pemeriksaan', 'formEntryAlat.klinis' => 'Keterangan klinis'];
    }

    /* ======================= PILIH PEMERIKSAAN ======================= */

    public function openModal(): void
    {
        if ($this->tolakBilaTerkunci()) {
            return;
        }
        if (!PemeriksaanAlat::siap()) {
            $this->dispatch('toast', type: 'error', message: 'Nomor pemeriksaan alat belum disiapkan di database (docs/ddl-pemeriksaan-alat.sql).');
            return;
        }
        $pilihan = PemeriksaanAlat::pilihanUntuk('RI', $this->poliId);
        if ($pilihan->isEmpty()) {
            $this->dispatch('toast', type: 'warning', message: 'Belum ada alat aktif untuk kunjungan ini di Master Alat PACS.');
            return;
        }
        $this->resetForm();
        // Modal nomor bisa ditutup dengan Esc; petunjuk di sini harus mengikuti alat yang dipilih, bukan nomor terakhir.
        $this->nomorTampil = '';
        $this->formEntryAlat['alatId'] = $pilihan->count() === 1 ? (string) $pilihan->keys()->first() : '';
        $this->pilihPemeriksaanTunggal();
        $this->dispatch('open-modal', name: "alat-pilih-ri-{$this->riHdrNo}");
    }

    /** Alat diganti: pemeriksaan ikut daftar alat baru. */
    public function updatedFormEntryAlatAlatId(): void
    {
        $this->pilihPemeriksaanTunggal();
        $this->resetValidation(['formEntryAlat.alatId', 'formEntryAlat.pemeriksaanId']);
    }

    /** Alat dengan satu pemeriksaan: langsung terpilih. */
    private function pilihPemeriksaanTunggal(): void
    {
        $pemeriksaanList = AlatPacs::pemeriksaanDariAlat((int) ($this->formEntryAlat['alatId'] ?? 0));
        $this->formEntryAlat['pemeriksaanId'] = $pemeriksaanList->count() === 1 ? (string) $pemeriksaanList->keys()->first() : '';
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: "alat-pilih-ri-{$this->riHdrNo}");
        $this->resetForm();
    }

    /** Entri baru untuk JSON kunjungan (pola susunEntri Obat dan Cairan RI/UGD). */
    private function susunEntri(string $nomor, object $alat, object $pemeriksaan): array
    {
        $user = auth()->user();

        return [
            'nomor' => $nomor,
            ...PemeriksaanAlat::salinanMaster($alat, $pemeriksaan),
            'klinis' => trim((string) ($this->formEntryAlat['klinis'] ?? '')),
            'order' => ['oleh' => (string) $user->myuser_name, 'kode' => (string) $user->myuser_code, 'waktu' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s')],
            'gambar' => null,
            'bacaan' => ['tgl' => '', 'hasil' => '', 'drId' => '', 'drName' => '', 'ttd' => null],
            'batal' => null,
        ];
    }

    /** Tambah pemeriksaan + nomor A1001, lalu tampilkan nomornya untuk diketik di alat. */
    public function addPemeriksaanAlat(): void
    {
        $this->validateWithToast();
        if ($this->tolakBilaTerkunci()) {
            return;
        }

        $alat = PemeriksaanAlat::pilihanUntuk('RI', $this->poliId)->get((int) ($this->formEntryAlat['alatId'] ?? 0));
        $pemeriksaan = AlatPacs::pemeriksaanDariAlat((int) ($this->formEntryAlat['alatId'] ?? 0))->get((int) ($this->formEntryAlat['pemeriksaanId'] ?? 0));
        if (!$alat || !$pemeriksaan) {
            $this->dispatch('toast', type: 'warning', message: 'Alat atau pemeriksaan ini baru saja diubah di Master Alat PACS. Pilih lagi.');
            return;
        }

        try {
            // Nomor diambil di luar transaksi: sequence tidak ikut batal, celah nomor tidak apa-apa.
            $nomor = PemeriksaanAlat::nomorBaru();
            $entriBaru = $this->susunEntri($nomor, $alat, $pemeriksaan);
            DB::transaction(function () use ($entriBaru) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                // Dokter pengirim = dokter kunjungan saat nomor dibuat (pola dr_pengirim radiologi).
                $entriBaru['order']['drPengirimId'] = (string) ($data['drId'] ?? '');
                $entriBaru['order']['drPengirim'] = (string) ($data['drDesc'] ?? '');
                $data['pemeriksaanAlat'] = array_values(array_merge((array) ($data['pemeriksaanAlat'] ?? []), [$entriBaru]));
                $this->updateJsonRI((int) $this->riHdrNo, $data);
                $this->appendAdminLogRI((int) $this->riHdrNo, "Pemeriksaan Alat {$entriBaru['nomor']} — {$entriBaru['pemeriksaan']} ({$entriBaru['alatName']})", 'MR');
            });
        } catch (\Throwable $exception) {
            report($exception);
            $this->dispatch('toast', type: 'error', message: 'Gagal membuat nomor: ' . $exception->getMessage());
            return;
        }

        $this->closeModal();
        $this->afterSave("Nomor {$nomor} dibuat.");
        $this->openNomorModal($nomor);
    }

    /* ======================= NOMOR UNTUK ALAT ======================= */

    public function openNomorModal(string $nomor): void
    {
        if (!$this->findEntri($nomor)) {
            return;
        }
        $this->nomorTampil = $nomor;
        $this->dispatch('open-modal', name: "alat-nomor-ri-{$this->riHdrNo}");
    }

    public function closeNomorModal(): void
    {
        $this->dispatch('close-modal', name: "alat-nomor-ri-{$this->riHdrNo}");
        $this->nomorTampil = '';
    }

    /* ======================= GAMBAR ======================= */

    public function cekGambar(string $nomor): void
    {
        $entri = $this->findEntri($nomor);
        if (!$entri || !empty($entri['bacaan']['ttd'])) {
            return;
        }
        // Alat FTP: PDF-nya diambil dan dijadikan DICOM dulu, baru dicari di Orthanc.
        $lewatFtp = PemeriksaanAlat::lewatFtp($entri);
        $alasanFtp = $lewatFtp ? app(BerkasAlat::class)->ambilNomor($nomor, 'RI', (string) $this->riHdrNo, (string) auth()->user()?->myuser_name) : null;
        try {
            $gambar = PemeriksaanAlat::cariGambar($nomor, $this->regNo);
        } catch (\Throwable $exception) {
            report($exception);
            $this->dispatch('toast', type: 'error', message: 'Server gambar (Orthanc) tidak bisa dihubungi. Coba lagi sebentar.');
            return;
        }
        if (!$gambar) {
            if ($lewatFtp) {
                $this->dispatch('toast', type: $alasanFtp ? 'warning' : 'info', message: $alasanFtp ?? "PDF {$nomor} belum ada di server FTP. Kirim dari alat dulu. Kalau sudah dikirim, cek PACS - Daftar Studi > Berkas Belum Cocok.");
                return;
            }
            $this->dispatch('toast', type: 'info', message: "Belum ada gambar dengan nomor {$nomor}. Pastikan nomor itu diketik di kolom Accession Number alat, lalu gambar dikirim.");
            return;
        }

        // Hasil sama dengan yang tersimpan → tidak disimpan ulang & tidak menambah Log Aktivitas.
        if (($entri['gambar'] ?? null) == $gambar) {
            $this->dispatch('toast', type: $alasanFtp ? 'warning' : 'info', message: $alasanFtp ?? "Tidak ada gambar baru untuk {$nomor} (tetap {$gambar['jumlah']} gambar).");
            return;
        }

        if (!$this->persistEntry($nomor, function (array &$entri) use ($gambar) {
            $entri['gambar'] = $gambar;
        }, "Pemeriksaan Alat {$nomor} — gambar masuk ({$gambar['jumlah']} gambar)")) {
            return;
        }

        $gambar['rmSama']
            ? $this->afterSave("{$gambar['jumlah']} gambar masuk untuk {$nomor}.")
            : $this->afterSave("No. RM di gambar ({$gambar['noRm']}) berbeda dengan pasien ini ({$this->regNo}). Periksa nomor yang diketik di alat.", 'error');

        // Dari modal Nomor: tombol di daftar kini "Bacaan", jadi modal Nomor ditutup dan Bacaan langsung dibuka.
        if ($this->nomorTampil === $nomor) {
            $this->closeNomorModal();
            if ($gambar['rmSama']) {
                $this->openBacaanModal($nomor);
            }
        }
    }

    /* ======================= BACAAN ======================= */

    public function openBacaanModal(string $nomor): void
    {
        $entri = $this->findEntri($nomor);
        if (!$entri) {
            return;
        }
        $this->resetForm();
        $bacaan = (array) ($entri['bacaan'] ?? []);
        $this->nomorBaca = $nomor;
        $this->bacaanTerkunci = !empty($bacaan['ttd']);
        $this->tglBacaan = (string) ($bacaan['tgl'] ?? '');
        // Bacaan masih kosong: mulai dari template bacaan pemeriksaannya di Master Alat PACS (bila ada).
        $this->hasilBacaan = is_string($bacaan['hasil'] ?? null) && $bacaan['hasil'] !== ''
            ? $bacaan['hasil']
            : PemeriksaanAlat::templateBacaan($entri);
        if (!$this->bacaanTerkunci && $this->tglBacaan === '') {
            $this->setTglBacaanSekarang();
        }
        $this->dispatch('open-modal', name: "alat-bacaan-ri-{$this->riHdrNo}");
    }

    public function closeBacaanModal(): void
    {
        $this->dispatch('close-modal', name: "alat-bacaan-ri-{$this->riHdrNo}");
        $this->resetForm();
    }

    /** Dokter aktif di master dokter yang sedang login (kode user = dr_id, pola radiologi); null bila ia bukan dokter. */
    public function dokterPembacaSaya(): ?object
    {
        $kodeSaya = trim((string) (auth()->user()->myuser_code ?? ''));

        return $kodeSaya === '' ? null : DB::table('rsmst_doctors')->where('dr_id', $kodeSaya)->where('active_status', '1')->first(['dr_id', 'dr_name']);
    }

    /** TTD-E perwakilan (atas nama dokter lain): pemegang Gate ri.dokumen.ttdPerwakilan (manager ke atas) yang bukan dokter. */
    public function bolehTtdPerwakilan(): bool
    {
        return (bool) auth()->user()?->can('ri.dokumen.ttdPerwakilan') && !$this->dokterPembacaSaya();
    }

    public function setTglBacaanSekarang(): void
    {
        $this->tglBacaan = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->resetValidation('tglBacaan');
    }

    /** Simpan bacaan sementara, tanpa TTD-E; boleh dicicil. */
    public function saveDraft(): void
    {
        if (!$this->bolehSimpanBacaan()) {
            return;
        }
        $this->validasiBacaan(false);
        $this->simpanBacaan(null);
    }

    /** TTD-E dokter pembaca sendiri: sekali klik, atas nama dirinya (pola TTD-E PPA modul dokumen). */
    public function ttdDokter(): void
    {
        $dokterSaya = $this->dokterPembacaSaya();
        if (!$dokterSaya) {
            $this->dispatch('toast', type: 'error', message: 'Anda bukan dokter pembaca pemeriksaan ini. Gunakan TTD-E Perwakilan.');
            return;
        }
        if (!$this->bolehSimpanBacaan()) {
            return;
        }
        $this->validasiBacaan(true);
        $this->simpanBacaan($dokterSaya);
    }

    /** Buka modal TTD-E Perwakilan: bacaan dicek lengkap dulu; dokter yang diwakili dipilih lewat LOV (awal kosong, wajib pilih). */
    public function openTtdPerwakilan(): void
    {
        if (!$this->bolehTtdPerwakilan()) {
            $this->dispatch('toast', type: 'error', message: 'TTD-E perwakilan hanya untuk manager ke atas (dokter cukup TTD-E atas nama sendiri).');
            return;
        }
        if (!$this->bolehSimpanBacaan()) {
            return;
        }
        $this->validasiBacaan(true);
        $this->reset(['dokterPembacaId', 'dokterPembacaName']);
        $this->resetValidation('dokterPembacaId');
        $this->versiLovPerwakilan++;
        $this->dispatch('open-modal', name: "alat-bacaan-ri-perwakilan-{$this->riHdrNo}");
    }

    public function closeTtdPerwakilan(): void
    {
        $this->dispatch('close-modal', name: "alat-bacaan-ri-perwakilan-{$this->riHdrNo}");
        $this->reset(['dokterPembacaId', 'dokterPembacaName']);
        $this->resetValidation('dokterPembacaId');
    }

    #[On('lov.selected.dokter-pembaca-alat-ri')]
    public function pilihDokterPembacaPerwakilan(string $target, ?array $payload = null): void
    {
        $this->dokterPembacaId = (string) ($payload['dr_id'] ?? '');
        $this->dokterPembacaName = (string) ($payload['dr_name'] ?? '');
        $this->resetValidation('dokterPembacaId');
    }

    #[On('lov.cleared.dokter-pembaca-alat-ri')]
    public function hapusDokterPembacaPerwakilan(): void
    {
        $this->reset(['dokterPembacaId', 'dokterPembacaName']);
    }

    /** TTD-E atas nama dokter terpilih; penekan tombol tercatat di bacaan.ttd (diwakilkan). */
    public function ttdPerwakilan(): void
    {
        if (!$this->bolehTtdPerwakilan() || !$this->bolehSimpanBacaan()) {
            return;
        }
        $this->validasiBacaan(true);
        $dokterDiwakili = $this->dokterPembacaId === '' ? null
            : DB::table('rsmst_doctors')->where('dr_id', $this->dokterPembacaId)->where('active_status', '1')->first(['dr_id', 'dr_name']);
        if (!$dokterDiwakili) {
            $this->addError('dokterPembacaId', $this->dokterPembacaId === '' ? 'Dokter Pembaca wajib dipilih.' : 'Dokter Pembaca tidak aktif di master dokter.');
            $this->dispatch('toast', type: 'error', message: 'Pilih dokter pembaca yang diwakili.');
            return;
        }
        if ($this->simpanBacaan($dokterDiwakili)) {
            $this->dispatch('close-modal', name: "alat-bacaan-ri-perwakilan-{$this->riHdrNo}");
        }
    }

    private function bolehSimpanBacaan(): bool
    {
        return $this->findEntri($this->nomorBaca) && !$this->bacaanTerkunci && !$this->tolakBilaTerkunci();
    }

    /** Form kedua di komponen ini: validasi inline (rules() milik form pilih pemeriksaan). TTD-E = Tgl & Hasil wajib. */
    private function validasiBacaan(bool $ttd): void
    {
        $this->validateWithToast(
            [
                'tglBacaan' => [$ttd ? 'required' : 'nullable', 'date_format:d/m/Y H:i:s'],
                'hasilBacaan' => [
                    'bail', $ttd ? 'required' : 'nullable', 'string', 'max:65000',
                    function ($attribute, $value, $fail) use ($ttd) {
                        if ($ttd && mb_strlen(trim(strip_tags((string) $value))) < 5) {
                            $fail('Hasil bacaan harus diisi (minimal 5 karakter teks).');
                        }
                    },
                ],
            ],
            [
                'tglBacaan.required' => ':attribute wajib diisi.',
                'tglBacaan.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
                'hasilBacaan.required' => ':attribute wajib diisi sebelum TTD-E.',
                'hasilBacaan.max' => ':attribute terlalu panjang.',
            ],
            ['tglBacaan' => 'Tgl Bacaan', 'hasilBacaan' => 'Hasil Bacaan'],
        );
    }

    /**
     * Tulis bacaan. $dokterPembaca null = draft (dokter pembaca tidak disentuh); terisi = TTD-E atas nama dokter itu
     * (drId/drName), penekan tombol di ttd. true bila tersimpan.
     */
    private function simpanBacaan(?object $dokterPembaca): bool
    {
        $ttd = $dokterPembaca !== null;
        $nomor = $this->nomorBaca;
        $tgl = trim($this->tglBacaan);
        $hasil = (string) $this->hasilBacaan;
        $drIdPembaca = (string) ($dokterPembaca->dr_id ?? '');
        $drNamePembaca = (string) ($dokterPembaca->dr_name ?? '');
        $user = auth()->user();
        $diwakilkan = $ttd && $drIdPembaca !== (string) $user->myuser_code;
        $tersimpan = $this->persistEntry($nomor, function (array &$entri) use ($ttd, $tgl, $hasil, $drIdPembaca, $drNamePembaca, $user) {
            if ($ttd && empty($entri['gambar'])) {
                throw new \RuntimeException('Gambar belum masuk. Klik Cek Gambar dulu.');
            }
            if ($ttd && empty($entri['gambar']['rmSama'])) {
                throw new \RuntimeException('No. RM di gambar berbeda dengan pasien ini. TTD-E ditolak.');
            }
            $entri['bacaan'] = array_merge((array) ($entri['bacaan'] ?? []), ['tgl' => $tgl, 'hasil' => $hasil], $ttd ? [
                'drId' => $drIdPembaca,
                'drName' => $drNamePembaca,
                'ttd' => ['nama' => (string) $user->myuser_name, 'kode' => (string) $user->myuser_code, 'waktu' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s')],
            ] : ['ttd' => null]);
        }, "Pemeriksaan Alat {$nomor} — " . ($ttd ? "TTD-E bacaan atas nama {$drNamePembaca}" . ($diwakilkan ? ", diwakilkan {$user->myuser_name}" : '') : 'simpan draft bacaan'));
        if (!$tersimpan) {
            return false;
        }

        if ($ttd) {
            $this->closeBacaanModal();
        }
        $this->afterSave($ttd ? "Bacaan {$nomor} ditandatangani atas nama {$drNamePembaca} dan dikunci." : "Draft bacaan {$nomor} tersimpan.");
        // TTD-E = bacaan sah → SATUSEHAT: order + bacaan + gambar (langkah pemeriksaan-alat). Sesudah transaksi selesai.
        if ($ttd && !AntreanSatuSehat::jadwalkanPemicuRi((string) $this->riHdrNo, 'bacaan-alat')) {
            $this->dispatch('toast', type: 'warning', message: 'Bacaan tersimpan, tapi kirim otomatis ke SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di kunjungan.', title: 'SATUSEHAT');
        }

        return true;
    }

    /* ======================= BUKA KUNCI ======================= */

    /** Boleh buka kunci: dokter pembaca / penekan TTD-E sendiri, atau pemegang Gate ri.dokumen.bukaKunci (pola Resume Medis). */
    public function bolehBukaKunci(): bool
    {
        $kodeSaya = (string) (auth()->user()->myuser_code ?? '');
        $bacaan = (array) ($this->findEntri($this->nomorBaca)['bacaan'] ?? []);
        $kodePemilikList = array_filter([(string) ($bacaan['ttd']['kode'] ?? ''), (string) ($bacaan['drId'] ?? '')]);

        return ($kodeSaya !== '' && in_array($kodeSaya, $kodePemilikList, true)) || (bool) auth()->user()?->can('ri.dokumen.bukaKunci');
    }

    /**
     * Buka kunci = cabut TTD-E; isi bacaan tetap, dikoreksi lalu TTD-E ulang.
     * TTD lama disimpan di bacaan.riwayatBukaKunci (jejak revisi; nanti dasar DiagnosticReport "corrected" ke SATUSEHAT).
     */
    public function bukaKunci(): void
    {
        $nomor = $this->nomorBaca;
        if ($nomor === '' || !$this->bacaanTerkunci || $this->tolakBilaTerkunci()) {
            return;
        }
        if (!$this->bolehBukaKunci()) {
            $this->dispatch('toast', type: 'error', message: 'Hanya dokter penanda tangan atau pemegang wewenang buka kunci.');
            return;
        }
        $pelaku = (string) (auth()->user()->myuser_name ?? '-');
        $namaLama = '';
        $tersimpan = $this->persistEntry($nomor, function (array &$entri) use ($pelaku, &$namaLama) {
            $namaLama = (string) (($entri['bacaan']['drName'] ?? '') ?: ($entri['bacaan']['ttd']['nama'] ?? '-'));
            $entri['bacaan']['riwayatBukaKunci'][] = [
                'ttdLama' => $entri['bacaan']['ttd'],
                'drIdLama' => (string) ($entri['bacaan']['drId'] ?? ''),
                'drNameLama' => (string) ($entri['bacaan']['drName'] ?? ''),
                'oleh' => $pelaku,
                'waktu' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
            ];
            $entri['bacaan']['ttd'] = null;
        }, "Pemeriksaan Alat {$nomor} — buka kunci bacaan, TTD-E dicabut (oleh {$pelaku})", true);
        if (!$tersimpan) {
            return;
        }

        $this->afterSave("Kunci {$nomor} dibuka — TTD-E {$namaLama} dicabut. Koreksi lalu TTD-E ulang.", 'warning');
        $this->openBacaanModal($nomor);
    }

    /* ======================= BATAL ======================= */

    /** Entri tidak dihapus: ditandai batal supaya nomornya tidak dipakai lagi. */
    /** Hapus = tandai batal (nomor A… tidak dipakai ulang); hanya sebelum gambar masuk. */
    public function removePemeriksaanAlat(string $nomor): void
    {
        if ($this->tolakBilaTerkunci()) {
            return;
        }
        $user = auth()->user();
        $tersimpan = $this->persistEntry($nomor, function (array &$entri) use ($user) {
            if (!empty($entri['gambar'])) {
                throw new \RuntimeException('Sudah ada gambar, tidak bisa dibatalkan.');
            }
            $entri['batal'] = ['oleh' => (string) $user->myuser_name, 'waktu' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s')];
        }, "Pemeriksaan Alat {$nomor} — dibatalkan");
        if ($tersimpan) {
            $this->closeNomorModal();
            $this->afterSave("Pemeriksaan {$nomor} dibatalkan. Nomornya tidak akan dipakai lagi.");
        }
    }

    /* ======================= CETAK ======================= */

    /** PDF hasil bacaan yang sudah TTD-E (pola cetak bacaan radiologi), diunduh langsung. */
    public function cetak(string $nomor)
    {
        $entri = $this->findEntri($nomor);
        if (!$entri || empty($entri['bacaan']['ttd'])) {
            $this->dispatch('toast', type: 'warning', message: 'Bacaan belum TTD-E, belum bisa dicetak.');
            return;
        }
        try {
            $pdf = PemeriksaanAlat::pdf($entri, $this->regNo, (string) ($this->findDataRI($this->riHdrNo)['drDesc'] ?? ''));
        } catch (\Throwable $exception) {
            report($exception);
            $this->dispatch('toast', type: 'error', message: 'Gagal mencetak: ' . $exception->getMessage());
            return;
        }

        return response()->streamDownload(fn() => print $pdf->output(), "hasil-{$nomor}-{$this->regNo}.pdf");
    }

    /* ======================= PINTU TULIS ======================= */

    /**
     * Satu pintu tulis untuk entri yang sudah ada: kunci baris, baca ulang, ubah HANYA kunci pemeriksaanAlat, simpan, catat log.
     * $ubah menerima entri (by reference) dan boleh melempar RuntimeException untuk membatalkan. false + toast bila gagal.
     */
    private function persistEntry(string $nomor, callable $ubah, string $logVerb, bool $untukBukaKunci = false): bool
    {
        try {
            DB::transaction(function () use ($nomor, $ubah, $logVerb, $untukBukaKunci) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                $daftar = (array) ($data['pemeriksaanAlat'] ?? []);
                $indeks = collect($daftar)->search(fn($entri) => ($entri['nomor'] ?? '') === $nomor);
                if ($indeks === false || !empty($daftar[$indeks]['batal'])) {
                    throw new \RuntimeException("Pemeriksaan {$nomor} tidak ditemukan. Muat ulang EMR.");
                }
                if (!empty($daftar[$indeks]['bacaan']['ttd']) !== $untukBukaKunci) {
                    throw new \RuntimeException($untukBukaKunci ? "Bacaan {$nomor} belum TTD-E." : "Bacaan {$nomor} sudah TTD-E dan terkunci.");
                }
                $ubah($daftar[$indeks]);
                $data['pemeriksaanAlat'] = $daftar;
                $this->updateJsonRI((int) $this->riHdrNo, $data);
                $this->appendAdminLogRI((int) $this->riHdrNo, $logVerb, 'MR');
            });
        } catch (\RuntimeException $exception) {
            $this->dispatch('toast', type: 'error', message: $exception->getMessage());
            return false;
        }

        return true;
    }

    private function afterSave(string $message, string $type = 'success'): void
    {
        $this->muatDariDokumen($this->findDataRI($this->riHdrNo));
        $this->dispatch('refresh-after-ri.saved');
        $this->dispatch('toast', type: $type, message: $message);
    }

    private function resetForm(): void
    {
        $this->reset(['formEntryAlat', 'nomorBaca', 'tglBacaan', 'dokterPembacaId', 'dokterPembacaName', 'hasilBacaan', 'bacaanTerkunci']);
        $this->resetValidation();
    }
};
?>
<div>
    <div class="flex items-center gap-3 mb-3">
        <x-primary-button type="button" class="shrink-0" wire:click="openModal" wire:loading.attr="disabled" wire:target="openModal" :disabled="$disabled">
            <span wire:loading.remove wire:target="openModal" class="inline-flex items-center gap-2"><x-ikon nama="tambah" /> Pemeriksaan dengan Alat</span>
            <span wire:loading wire:target="openModal"><x-loading /> Memuat...</span>
        </x-primary-button>
        <p class="flex-1 min-w-0 text-sm leading-snug text-muted dark:text-gray-400">Alat dan pemeriksaan dari Master Alat PACS; dibaca dokter sendiri.</p>
    </div>

    <x-modul-dokumen.tabel-daftar :kolom="['Nomor', 'Pemeriksaan', 'Aksi' => 'text-right']">
        @forelse ($daftarPemeriksaanAlat as $entri)
            @php
                $gambar = $entri['gambar'] ?? null;
                $ttd = $entri['bacaan']['ttd'] ?? null;
                $nomor = $entri['nomor'];
            @endphp
            <tbody class="border-b border-hairline dark:border-gray-700" wire:key="alat-{{ $nomor }}">
                <tr class="hover:bg-surface-soft dark:hover:bg-gray-800/60">
                    <td class="px-4 py-3 align-top whitespace-nowrap">
                        <div class="font-mono text-lg font-bold text-ink dark:text-gray-100">{{ $nomor }}</div>
                        <div class="text-sm text-muted">{{ $entri['order']['waktu'] ?? '' }}</div>
                        <div class="mt-1">
                            @if (!$gambar)
                                <x-badge variant="gray">Menunggu gambar</x-badge>
                            @elseif (empty($gambar['rmSama']))
                                <x-badge variant="danger">No. RM gambar {{ $gambar['noRm'] ?: 'kosong' }}</x-badge>
                            @elseif ($ttd)
                                <x-badge variant="success">TTD-E</x-badge>
                            @else
                                <x-badge variant="warning">Belum TTD-E</x-badge>
                                @if (filled($entri['order']['drPengirim'] ?? ''))
                                    <div class="mt-1 text-xs text-muted">menunggu {{ $entri['order']['drPengirim'] }}</div>
                                @endif
                            @endif
                        </div>
                    </td>
                    <td class="px-4 py-3 align-top text-body">
                        <div class="text-base font-semibold text-ink dark:text-gray-100">{{ $entri['pemeriksaan'] }}</div>
                        {{-- Alat yang benar-benar merekam (dari folder FTP) didahulukan daripada alat yang dipilih. --}}
                        @if (filled($gambar['alatRekam'] ?? ''))
                            <div class="text-sm text-muted">Direkam di {{ $gambar['alatRekam'] }}</div>
                        @elseif (filled($entri['alatName'] ?? ''))
                            <div class="text-sm text-muted">{{ $entri['alatName'] }}</div>
                        @endif
                        @if (filled($entri['klinis'] ?? ''))
                            <div class="text-sm line-clamp-2" title="{{ $entri['klinis'] }}">{{ $entri['klinis'] }}</div>
                        @endif
                        <div class="text-sm text-muted">{{ $entri['order']['oleh'] ?? '' }}</div>
                        @if (filled($entri['bacaan']['drName'] ?? ''))
                            <div class="text-sm text-muted">Pembaca: <span class="font-medium text-body dark:text-gray-300">{{ $entri['bacaan']['drName'] }}</span></div>
                        @endif
                    </td>
                    <td class="px-4 py-3 align-top">
                        {{-- Satu tombol per baris: belum ada gambar → modal Nomor (Cek Gambar & Batal di sana);
                             sudah ada gambar → modal Bacaan (Lihat Gambar, Cek Ulang Gambar, Cetak di sana). --}}
                        <div class="flex justify-end">
                            @if ($gambar)
                                <x-primary-button type="button" wire:click="openBacaanModal('{{ $nomor }}')">
                                    <x-ikon nama="{{ $ttd ? 'lihat' : 'ubah' }}" /> Bacaan
                                </x-primary-button>
                            @else
                                <x-primary-button type="button" wire:click="openNomorModal('{{ $nomor }}')">
                                    <x-ikon nama="lihat" /> Nomor
                                </x-primary-button>
                            @endif
                        </div>
                    </td>
                </tr>
            </tbody>
        @empty
            <x-modul-dokumen.baris-kosong :kolom="3" pesan="Belum ada pemeriksaan dengan alat" />
        @endforelse
    </x-modul-dokumen.tabel-daftar>

    @php
        $alatPemeriksaanList = \App\Support\Pacs\AlatPacs::alatPemeriksaanList();
        $pilihanAlat = \App\Support\Pacs\PemeriksaanAlat::pilihanUntuk('RI', $poliId, $alatPemeriksaanList);
        $alatDipilih = $pilihanAlat->get((int) ($formEntryAlat['alatId'] ?? 0));
        $pemeriksaanList = \App\Support\Pacs\AlatPacs::pemeriksaanDariAlat((int) ($alatDipilih->alat_id ?? 0));
        $lewatFtp = $nomorTampil !== ''
            ? \App\Support\Pacs\PemeriksaanAlat::lewatFtp(collect($daftarPemeriksaanAlat)->firstWhere('nomor', $nomorTampil) ?? [], $alatPemeriksaanList)
            : $alatDipilih && \App\Support\Pacs\AlatPacs::kirimFtp($alatDipilih);
    @endphp
    {{-- Pilih alat --}}
    <x-modal name="alat-pilih-ri-{{ $riHdrNo }}" size="full" height="full" focusable>
        <div class="flex flex-col h-full">
            <x-modul-dokumen.header judul="Pemeriksaan dengan Alat" jalur="RI" tutup="closeModal"
                ikon="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            <div class="flex-1 px-6 py-5 overflow-y-auto">
                <div class="max-w-3xl space-y-5">
                    <div>
                        <x-input-label value="Alat" required />
                        <x-select-input wire:model.live="formEntryAlat.alatId" class="w-full mt-1" :error="$errors->has('formEntryAlat.alatId')">
                            <option value="">— pilih —</option>
                            @foreach ($pilihanAlat as $idAlat => $alat)
                                <option value="{{ $idAlat }}">{{ $alat->alat_name }}</option>
                            @endforeach
                        </x-select-input>
                        <x-input-error :messages="$errors->get('formEntryAlat.alatId')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Pemeriksaan" required />
                        <x-select-input wire:model="formEntryAlat.pemeriksaanId" wire:key="pemeriksaan-alat-{{ $formEntryAlat['alatId'] ?? '' }}" :disabled="$pemeriksaanList->isEmpty()"
                            class="w-full mt-1" :error="$errors->has('formEntryAlat.pemeriksaanId')">
                            <option value="">— pilih —</option>
                            @foreach ($pemeriksaanList as $idPemeriksaan => $pemeriksaan)
                                <option value="{{ $idPemeriksaan }}">{{ $pemeriksaan->pemeriksaan_name }}</option>
                            @endforeach
                        </x-select-input>
                        <x-input-error :messages="$errors->get('formEntryAlat.pemeriksaanId')" class="mt-1" />
                        @if ($alatDipilih && $pemeriksaanList->isEmpty())
                            <p class="mt-1 text-sm text-muted">Alat ini belum punya pemeriksaan. Tambahkan di Master Alat PACS, tombol Edit alat itu.</p>
                        @endif
                    </div>
                    <div>
                        <x-input-label value="Keterangan klinis" required />
                        <x-textarea wire:model="formEntryAlat.klinis" rows="4" class="w-full mt-1" placeholder="mis. nyeri dada 2 jam, atau G2P1A0 hamil 12 minggu" :error="$errors->has('formEntryAlat.klinis')" />
                        <x-input-error :messages="$errors->get('formEntryAlat.klinis')" class="mt-1" />
                    </div>
                    <div class="p-4 text-sm border rounded-xl border-hairline bg-surface-soft text-body dark:bg-gray-800/40 dark:border-gray-700 dark:text-gray-300">
                        Setelah <span class="font-semibold">Buat Nomor</span>, nomor pemeriksaan (mis. <span class="font-mono font-semibold">A1001</span>) diketik di alat
                        @if ($lewatFtp)
                            pada kolom <span class="font-semibold">ID Pasien</span>, bukan No. RM, supaya PDF-nya masuk ke pasien ini.
                        @else
                            pada kolom <span class="font-semibold">Accession Number</span>, dan No. RM pasien di kolom <span class="font-semibold">Patient ID</span>.
                        @endif
                    </div>
                </div>
            </div>
            <div class="sticky bottom-0 z-10 px-6 py-4 border-t shrink-0 bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" ukuran="w-5 h-5" /> Batal</x-secondary-button>
                    <x-primary-button type="button" wire:click="addPemeriksaanAlat" wire:loading.attr="disabled" wire:target="addPemeriksaanAlat" class="gap-2 min-w-[160px] justify-center">
                        <span wire:loading.remove wire:target="addPemeriksaanAlat" class="flex items-center gap-1.5"><x-ikon nama="tambah" ukuran="w-5 h-5" /> Buat Nomor</span>
                        <span wire:loading wire:target="addPemeriksaanAlat"><x-loading class="w-4 h-4" /> Membuat...</span>
                    </x-primary-button>
                </div>
            </div>
        </div>
    </x-modal>

    {{-- Nomor untuk diketik di alat — modal sedang di tengah; yang diketik di alat (nomor & No. RM) paling besar --}}
    <x-modal name="alat-nomor-ri-{{ $riHdrNo }}" size="lg" focusable>
        @if ($nomorTampil !== '')
            <div class="px-6 py-6 space-y-5 text-center" x-data="{ tersalin: false }">
                <p class="text-sm text-muted">Ketik di alat sebelum memeriksa · <span class="font-medium text-ink dark:text-gray-200">{{ $regName }}</span></p>

                <div class="py-4 border rounded-2xl border-brand-green/30 bg-brand-green/5 dark:border-brand-lime/30 dark:bg-brand-lime/5">
                    <p class="text-xs font-semibold tracking-wider uppercase text-muted">{{ $lewatFtp ? 'ID Pasien di alat' : 'Accession Number' }}</p>
                    <p class="font-mono font-bold tracking-widest text-7xl text-brand-green dark:text-brand-lime">{{ $nomorTampil }}</p>
                </div>

                @if ($lewatFtp)
                    <p class="text-sm text-body dark:text-gray-300">Jangan ketik No. RM di kolom itu. PDF masuk ke pasien ini lewat nomor di atas.</p>
                @else
                    <div class="py-3 border rounded-2xl border-hairline bg-surface-soft dark:border-gray-700 dark:bg-gray-800/40">
                        <p class="text-xs font-semibold tracking-wider uppercase text-muted">Patient ID (No. RM)</p>
                        <p class="font-mono text-4xl font-bold tracking-wider text-ink dark:text-gray-100">{{ $regNo }}</p>
                    </div>
                @endif

                <p class="text-xs text-muted">{{ $lewatFtp ? 'Setelah PDF dikirim dari alat, klik' : 'Setelah gambar dikirim dari alat, klik' }} <span class="font-semibold">Cek Gambar</span>.</p>

                <div class="flex flex-wrap justify-center gap-3">
                    @if (!$disabled)
                        <x-confirm-button variant="danger-soft" :action="'removePemeriksaanAlat(\'' . $nomorTampil . '\')'" title="Batalkan pemeriksaan?"
                            message="Nomor {{ $nomorTampil }} tidak akan dipakai lagi. Batalkan hanya bila pemeriksaan tidak jadi dilakukan." confirmText="Batalkan"
                            wire:key="batal-alat-{{ $nomorTampil }}">
                            <x-ikon nama="batalkan" /> Batal
                        </x-confirm-button>
                    @endif
                    <x-ghost-button type="button" x-on:click="navigator.clipboard?.writeText('{{ $nomorTampil }}'); tersalin = true">
                        <x-ikon nama="salin" /> <span x-text="tersalin ? 'Tersalin' : 'Salin Nomor'"></span>
                    </x-ghost-button>
                    <x-secondary-button type="button" wire:click="closeNomorModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    <x-primary-button type="button" wire:click="cekGambar('{{ $nomorTampil }}')" wire:loading.attr="disabled" wire:target="cekGambar">
                        <span wire:loading.remove wire:target="cekGambar" class="inline-flex items-center gap-2"><x-ikon nama="cari" /> Cek Gambar</span>
                        <span wire:loading wire:target="cekGambar"><x-loading /> Mencari...</span>
                    </x-primary-button>
                </div>
            </div>
        @endif
    </x-modal>

    {{-- Bacaan — pola Hasil Bacaan radiologi: Tgl Bacaan + Hasil Bacaan (TinyMCE), Simpan Draft / TTD-E & Kunci --}}
    <x-modal name="alat-bacaan-ri-{{ $riHdrNo }}" size="full" height="full" focusable>
        @php $entriBaca = $nomorBaca !== '' ? collect($daftarPemeriksaanAlat)->firstWhere('nomor', $nomorBaca) : null; @endphp
        <div class="flex flex-col h-full">
            <x-modul-dokumen.header :judul="'Hasil Bacaan ' . ($entriBaca['pemeriksaan'] ?? '') . ' · ' . $nomorBaca" jalur="RI" tutup="closeBacaanModal"
                ikon="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />

            <div class="flex-1 px-6 py-5 space-y-4 overflow-y-auto">
                @if ($entriBaca)
                    {{-- Ringkasan — tabel bergaris sama dengan tabel Hasil Bacaan (keterangan tebal di kiri). Dua pasang kolom
                         supaya pendek dan Hasil Bacaan naik ke atas; Lihat Gambar di kanan. --}}
                    @php($revisiKe = count((array) ($entriBaca['bacaan']['riwayatBukaKunci'] ?? [])))
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
                        <table class="w-full text-base border-collapse text-body dark:text-gray-200">
                            <tr>
                                <th class="w-28 px-3 py-1.5 font-semibold text-left align-top border border-gray-400 text-ink whitespace-nowrap dark:text-gray-100 dark:border-gray-600">Klinis</th>
                                <td class="px-3 py-1.5 align-top border border-gray-400 dark:border-gray-600">{{ $entriBaca['klinis'] ?: '-' }}</td>
                                <th class="w-28 px-3 py-1.5 font-semibold text-left align-top border border-gray-400 text-ink whitespace-nowrap dark:text-gray-100 dark:border-gray-600">Gambar</th>
                                <td class="whitespace-nowrap px-3 py-1.5 align-top border border-gray-400 dark:border-gray-600">{{ $entriBaca['gambar']['jumlah'] ?? 0 }} gambar · {{ $entriBaca['gambar']['waktu'] ?? '-' }}</td>
                            </tr>
                            @if ($bacaanTerkunci)
                                <tr>
                                    <th class="px-3 py-1.5 font-semibold text-left align-top border border-gray-400 text-ink whitespace-nowrap dark:text-gray-100 dark:border-gray-600">TTD-E</th>
                                    @php($namaPembacaTerkunci = ($entriBaca['bacaan']['drName'] ?? '') ?: ($entriBaca['bacaan']['ttd']['nama'] ?? '-'))
                                    @php($diwakilkanTerkunci = filled($entriBaca['bacaan']['drId'] ?? '') && ($entriBaca['bacaan']['ttd']['kode'] ?? '') !== $entriBaca['bacaan']['drId'])
                                    <td class="px-3 py-1.5 align-top border border-gray-400 dark:border-gray-600"><span class="font-semibold">{{ $namaPembacaTerkunci }}</span> · {{ $entriBaca['bacaan']['ttd']['waktu'] ?? '' }}
                                        @if ($diwakilkanTerkunci)
                                            <span class="block text-sm text-muted">diwakilkan {{ $entriBaca['bacaan']['ttd']['nama'] ?? '-' }}</span>
                                        @endif
                                        <span class="inline-flex items-center gap-1 ml-2 text-sm text-amber-700 dark:text-amber-400"><x-ikon nama="kunci" ukuran="w-3.5 h-3.5" /> Terkunci</span>
                                        @if ($revisiKe > 0)
                                            <x-badge variant="warning" class="ml-1">Revisi {{ $revisiKe }}</x-badge>
                                        @endif
                                    </td>
                                    <th class="px-3 py-1.5 font-semibold text-left align-top border border-gray-400 text-ink whitespace-nowrap dark:text-gray-100 dark:border-gray-600">Tgl Bacaan</th>
                                    <td class="whitespace-nowrap px-3 py-1.5 align-top border border-gray-400 dark:border-gray-600">{{ $tglBacaan !== '' ? $tglBacaan : '-' }}</td>
                                </tr>
                            @endif
                        </table>
                        <div class="flex items-center self-end gap-2 shrink-0 lg:flex-col lg:items-stretch lg:self-center">
                            @if (!empty($entriBaca['gambar']['studyUid']))
                                <a href="{{ route('pacs.viewer', ['path' => 'viewer', 'StudyInstanceUIDs' => $entriBaca['gambar']['studyUid']]) }}" target="_blank" rel="noopener">
                                    <x-ghost-button type="button" class="w-full"><x-ikon nama="lihat" /> Lihat Gambar</x-ghost-button>
                                </a>
                            @endif
                            @if (!$bacaanTerkunci && !$disabled)
                                {{-- Gambar susulan dari alat (jumlah bertambah) — hanya selama belum TTD-E --}}
                                <x-ghost-button type="button" wire:click="cekGambar('{{ $nomorBaca }}')" wire:loading.attr="disabled" wire:target="cekGambar">
                                    <span wire:loading.remove wire:target="cekGambar" class="inline-flex items-center gap-2"><x-ikon nama="cari" /> Cek Ulang Gambar</span>
                                    <span wire:loading wire:target="cekGambar"><x-loading /> Mencari...</span>
                                </x-ghost-button>
                            @endif
                        </div>
                    </div>
                @endif

                @if ($bacaanTerkunci)
                    <x-modul-dokumen.banner jenis="lihat" />
                    <div>
                        <x-input-label value="Hasil Bacaan" />
                        {{-- Hasil bacaan HTML: huruf text-base, tabel bergaris, kolom keterangan (kiri) tebal --}}
                        <div class="p-4 mt-1 text-base leading-relaxed border rounded-xl border-hairline bg-canvas text-body dark:bg-gray-900 dark:border-gray-700 dark:text-gray-200
                            [&_table]:w-full [&_table]:border-collapse [&_table]:mb-3 [&_td]:border [&_td]:border-gray-400 [&_td]:px-3 [&_td]:py-1.5 [&_th]:border [&_th]:border-gray-400 [&_th]:px-3 [&_th]:py-1.5
                            [&_td:first-child]:font-semibold [&_td:first-child]:text-ink dark:[&_td:first-child]:text-gray-100 [&_p]:mb-2 [&_strong]:text-ink dark:[&_strong]:text-gray-100">
                            {!! $hasilBacaan !== '' ? $hasilBacaan : '<p>-</p>' !!}
                        </div>
                    </div>
                @else
                    <div>
                        <x-input-label value="Tgl Bacaan" required />
                        <div class="mt-1 flex items-center gap-1.5 max-w-sm">
                            <div class="flex-1">
                                <x-text-input wire:model="tglBacaan" placeholder="dd/mm/yyyy HH:mm:ss" class="w-full" :error="$errors->has('tglBacaan')" />
                            </div>
                            <x-now-button wire:click="setTglBacaanSekarang" title="Set Tgl Bacaan ke sekarang" />
                        </div>
                        <x-input-error :messages="$errors->get('tglBacaan')" class="mt-1" />
                    </div>
                @endif
                <div @class(['hidden' => $bacaanTerkunci])>
                    <x-input-label value="Hasil Bacaan" required />
                    <x-tinymce-editor
                        name="hasilBacaan"
                        placeholder="Tulis hasil bacaan…"
                        height="500"
                        modal-event="alat-bacaan-ri-{{ $riHdrNo }}"
                        flush-event="alat-bacaan-ri.flush"
                        content-style="body{font-size:16px} table{width:100%;border-collapse:collapse} td,th{border:1px solid #9ca3af;padding:6px 10px} td:first-child{font-weight:600}"
                        class="mt-1"
                    />
                    <x-input-error :messages="$errors->get('hasilBacaan')" class="mt-1" />
                    <p class="mt-1 text-xs text-muted">Toolbar seperti Word, mendukung <strong>tabel</strong> untuk ukuran (CRL, DJJ, dimensi, dst.).</p>
                </div>
            </div>

            @php($dokterPembacaSaya = !$bacaanTerkunci && $nomorBaca !== '' ? $this->dokterPembacaSaya() : null)
            @php($bolehTtdPerwakilan = !$bacaanTerkunci && $nomorBaca !== '' && $this->bolehTtdPerwakilan())
            <div class="sticky bottom-0 z-10 px-6 py-4 border-t shrink-0 bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p @class(['flex items-center gap-1.5 text-sm', 'text-sky-600 dark:text-sky-400' => $bacaanTerkunci, 'text-muted dark:text-gray-400' => !$bacaanTerkunci])>
                        @if ($bacaanTerkunci)
                            <x-ikon nama="lihat" />
                        @else
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                        @endif
                        <span>
                            @if ($bacaanTerkunci)
                                Mode lihat — bacaan terkunci, tidak dapat diubah.
                            @elseif ($dokterPembacaSaya)
                                Simpan Draft = tanpa TTD. TTD-E &amp; Kunci = atas nama <span class="font-semibold">{{ $dokterPembacaSaya->dr_name }}</span> (Anda), lalu terkunci.
                            @elseif ($bolehTtdPerwakilan)
                                Anda bukan dokter pembaca — TTD-E Perwakilan: pilih dokter yang diwakili, nama Anda tercatat sebagai yang mewakilkan.
                            @else
                                Simpan Draft = tanpa TTD. Menunggu TTD-E dokter pembaca.
                            @endif
                        </span>
                    </p>
                    <div class="flex flex-wrap items-center justify-end gap-3 ml-auto">
                        @if ($bacaanTerkunci && !$disabled && $nomorBaca !== '' && $this->bolehBukaKunci())
                            <x-confirm-button variant="warning-soft" action="bukaKunci()" title="Buka Kunci Bacaan {{ $nomorBaca }}"
                                message="TTD-E akan dicabut dan bacaan kembali bisa diedit. Hasil yang sudah dicetak tidak berlaku lagi sampai TTD-E ulang. Lanjutkan?"
                                confirmText="Ya, Buka Kunci" wire:key="buka-kunci-alat-{{ $nomorBaca }}">
                                <x-ikon nama="buka-kunci" class="mr-1" /> Buka Kunci
                            </x-confirm-button>
                        @endif
                        <x-secondary-button type="button" wire:click="closeBacaanModal"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        @if ($bacaanTerkunci)
                            <x-cetak-button wire:click="cetak('{{ $nomorBaca }}')" label="Cetak" />
                        @endif
                        @if (!$bacaanTerkunci && !$disabled)
                            <x-secondary-button type="button"
                                x-on:click="window.dispatchEvent(new Event('alat-bacaan-ri.flush')); $nextTick(() => $wire.saveDraft())"
                                wire:loading.attr="disabled" wire:target="saveDraft">
                                <span wire:loading.remove wire:target="saveDraft" class="inline-flex items-center gap-1.5"><x-ikon nama="simpan" ukuran="w-5 h-5" /> Simpan Draft</span>
                                <span wire:loading wire:target="saveDraft"><x-loading class="w-4 h-4" /> Menyimpan...</span>
                            </x-secondary-button>
                            @if ($bolehTtdPerwakilan)
                                {{-- Perwakilan: manager ke atas yang bukan dokter (dokter cukup TTD-E atas nama sendiri) --}}
                                <x-outline-button type="button"
                                    x-on:click="window.dispatchEvent(new Event('alat-bacaan-ri.flush')); $nextTick(() => $wire.openTtdPerwakilan())"
                                    wire:loading.attr="disabled" wire:target="openTtdPerwakilan">
                                    <x-ikon nama="ttd" ukuran="w-5 h-5" /> TTD-E Perwakilan
                                </x-outline-button>
                            @endif
                            @if ($dokterPembacaSaya)
                                <x-confirm-button variant="primary" action="ttdDokter()" title="TTD-E bacaan?"
                                    message="Bacaan {{ $nomorBaca }} ditandatangani atas nama {{ $dokterPembacaSaya->dr_name }} (Anda) dan dikunci." confirmText="TTD-E & Kunci">
                                    <x-ikon nama="ttd" ukuran="w-5 h-5" /> TTD-E &amp; Kunci
                                </x-confirm-button>
                            @endif
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </x-modal>

    {{-- TTD-E Perwakilan — tampilan dialog konfirmasi (x-confirm-button: header kecil ikon setujui, isi, Batal / Ya) karena
         itu pola TTD perwakilan Pengkajian Medis; bedanya ada LOV dokter (semua dokter aktif) untuk memilih yang diwakili. --}}
    <x-modal name="alat-bacaan-ri-perwakilan-{{ $riHdrNo }}" size="md" padding="p-0" focusable>
        <div class="overflow-hidden rounded-2xl bg-canvas dark:bg-gray-900">
            <div class="flex items-center gap-3 px-5 py-2.5 border-b bg-surface-soft border-hairline dark:bg-gray-800 dark:border-gray-700">
                <div class="flex items-center justify-center w-7 h-7 rounded-lg shrink-0 bg-brand-green/10 text-brand-green dark:bg-brand-lime/15 dark:text-brand-lime">
                    <x-ikon nama="setujui" />
                </div>
                <h3 class="flex-1 min-w-0 text-sm font-semibold truncate text-ink dark:text-gray-100">TTD-E Perwakilan Bacaan {{ $nomorBaca }}?</h3>
                <x-icon-button color="gray" type="button" wire:click="closeTtdPerwakilan" class="ml-auto shrink-0">
                    <span class="sr-only">Tutup</span>
                    <svg class="w-4 h-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                </x-icon-button>
            </div>

            <div class="px-5 py-4 space-y-3">
                <livewire:lov.dokter.lov-dokter target="dokter-pembaca-alat-ri" label="Atas nama dokter" placeholder="Ketik kode/nama dokter..."
                    wire:key="lov-dokter-pembaca-alat-{{ $riHdrNo }}-{{ $versiLovPerwakilan }}" />
                <x-input-error :messages="$errors->get('dokterPembacaId')" />
                <p class="text-sm leading-relaxed text-ink dark:text-gray-200">
                    Bacaan ditandatangani ATAS NAMA dokter yang dipilih lalu terkunci. Nama Anda
                    (<span class="font-semibold">{{ auth()->user()->myuser_name ?? '-' }}</span>) tercatat sebagai perwakilan.
                    Bila keliru: Buka Kunci lalu TTD ulang.
                </p>
            </div>

            <div class="flex items-center justify-end gap-2 px-5 py-3 border-t border-hairline dark:border-gray-700">
                <x-secondary-button type="button" wire:click="closeTtdPerwakilan"><x-ikon nama="batal" /> Batal</x-secondary-button>
                <x-primary-button type="button" wire:click="ttdPerwakilan" wire:loading.attr="disabled" wire:target="ttdPerwakilan" :disabled="$dokterPembacaId === ''">
                    <span wire:loading.remove wire:target="ttdPerwakilan" class="flex items-center gap-1.5"><x-ikon nama="setujui" /> Ya, TTD Perwakilan</span>
                    <span wire:loading wire:target="ttdPerwakilan" class="flex items-center gap-1.5"><x-loading class="w-4 h-4" /> Memproses...</span>
                </x-primary-button>
            </div>
        </div>
    </x-modal>
</div>

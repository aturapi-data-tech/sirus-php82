<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/laporan-persalinan-ugd/rm-laporan-persalinan-ugd-actions.blade.php
// Port dari RI (laporan-persalinan-ri) — blade cetak DIPAKAI BERSAMA RI (satu formulir satu kode RM).
// Ubah logika di RI = ubah juga salinan UGD ini.
// Dokumen VK/Kebidanan — Laporan Tindakan Persalinan (RM 44.c).
// Pola: multi-entri (Draft + Lanjutkan Pengisian + TTD-Kunci + Lihat read-only + tabel expandable),
// disimpan ke datadaftarugd_json. Tiap entri = 1 laporan persalinan; cetak = SATU lembar per entri.
// Kunci entri stabil = createdAt. TTD = stempel nama user login (ttdSaya = FINALIZE/kunci), tanpa TTD gambar.
// [scan] = field dari form fisik; [akr] = tambahan akreditasi (PONEK / Prognas 1).

use Livewire\Attributes\On;
use Livewire\Component;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\TtdUser;
use App\Services\SatuSehat\AntreanSatuSehat;

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $rjNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-laporan-persalinan-ugd'];

    /** Key penyimpanan di datadaftarugd_json */
    private string $jsonKey = 'laporanPersalinanUGD';

    public array $newForm = [
        // Jenis Partus
        'jenisPartus'         => '',   // Partus Spontan | Partus Buatan
        'indikasi'            => '',
        'uraianTindakan'            => '',   // narasi tindakan (kotak besar di atas formulir kertas)
        // BAYI — baris berulang: satu persalinan bisa menghasilkan bayi kembar (gemelli),
        // dan tiap bayi punya BB/PB/APGAR/jenis kelamin/keadaan sendiri. Lihat bayiKosong().
        'bayi'                => [],
        // PLASENTA
        'plasentaLahirTgl'    => '',
        'plasentaCara'        => '',   // Spontan | Manual
        'plasentaJenis'       => '',   // Lengkap | Tidak Lengkap
        'plasentaBerat'       => '',   // gr
        'plasentaDiameter'    => '',   // cm
        // TALI PUSAT
        'taliPusatInsersi'    => '',
        'taliPusatPanjang'    => '',   // cm
        // SELAPUT JANIN
        'selaputKeadaan'      => '',   // Lengkap | Tidak Lengkap
        'selaputRobekan'      => '',
        'selaputLain'         => '',
        // PERLUKAAN JALAN LAHIR
        'lukaPerineum'        => '',
        'episiotomi'          => '',   // Ya | Tidak
        'rupturaPerinei'      => '',   // Tidak | Tk I | Tk II | Tk III
        'lukaVagina'          => '',
        'lukaServiks'         => '',
        // KALA IV
        'kalaIvHb'            => '',
        'kalaIvSuhu'         => '',
        'kalaIvSistolik'     => '',   // mmHg
        'kalaIvDiastolik'    => '',   // mmHg
        'kalaIvNadi'         => '',
        'kalaIvRr'           => '',
        'kalaIvTfu'          => '',
        'kalaIvKontraksi'    => '',
        'perdarahanKalaIii'  => '',   // cc
        'perdarahanKalaIv'   => '',   // cc
        // TAMBAHAN AKREDITASI (PONEK / Prognas 1)
        'imdDilakukan'       => '',   // [akr] Ya | Tidak
        'imdTglJam'          => '',   // [akr] tgl+jam IMD — 'd/m/Y H:i:s'
        'imdDurasiMenit'     => '',   // [akr]
        'imdAlasanTidak'     => '',   // [akr]
        'rawatGabung'        => '',   // [akr] Ya | Tidak
        'asiKonseling'       => '',   // [akr] Ya | Tidak
        'pmkDilakukan'       => '',   // [akr] Ya | Tidak | Tidak Perlu (BBLR)
        // Penutup
        'ttd'                => '',   // nama penanda-tangan (myuser_name)
        'ttdDate'            => '',   // tgl/jam TTD (d/m/Y H:i:s)
        'ttdCode'            => '',   // myuser_code penanda-tangan
    ];

    // Field penyusun baris bayi baru (di atas tabel) — dikosongkan lagi tiap kali Tambah.
    public string $bayiLahir = '';
    public string $bayiJenisKelamin = '';
    public string $bayiKeadaan = '';
    public string $bayiBb = '';
    public string $bayiPb = '';
    public string $bayiApgar = '';
    public string $bayiResusitasi = '';
    public string $bayiUkKepalaBt = '';
    public string $bayiUkKepalaBp = '';
    public string $bayiUkKepalaFo = '';
    public string $bayiUkKepalaMo = '';
    public string $bayiUkKepalaOb = '';
    public string $bayiCaputSuksedanium = '';
    public string $bayiCephalHematoma = '';
    public string $bayiAtresiaAni = '';
    public string $bayiLain = '';

    public array $entriList = [];

    // Kunci entri yang sedang diedit (createdAt = kunci stabil, di-set saat entri pertama dibuat).
    // null = sedang membuat entri baru.
    public ?string $editingKey = null;

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    // true = entri terkunci sedang ditampilkan di form dalam mode read-only (lihat saja, tak bisa edit).
    public bool $viewOnly = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->entriList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }

    protected function rules(): array
    {
        return [];
    }

    protected function messages(): array
    {
        return [];
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-laporan-persalinan-ugd']);

        if ($this->rjNo) {
            $data = $this->findDataUGD($this->rjNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $disabled;
            }
        }
    }

    /* ===============================
     | OPEN / CLOSE MODAL
     =============================== */
    public function openModal(): void
    {
        if (!$this->rjNo || $this->disabled || !$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah entri.');
            return;
        }

        $this->cancelEdit();
        $this->bukaFormulir();
    }

    /** Daftar dibaca ulang dari DB: petugas lain bisa saja sudah menambah, mengubah, atau mengunci entri. */
    private function bacaUlangDokumen(): bool
    {
        $data = $this->findDataUGD($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $this->disabled;

        return true;
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, lanjutan draft, atau hanya lihat). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: 'laporan-persalinan-ugd');
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('laporan-persalinan-ugd-bersih');
        $this->dispatch('close-modal', name: 'laporan-persalinan-ugd');
    }

    /* ===============================
     | SET TANGGAL/JAM SEKARANG
     =============================== */
    // Kolom tanggal+jam (tombol x-now-button) — format seragam repo 'dd/mm/yyyy HH:mm:ss'.
    public function setNow(string $field): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm[$field] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    // Tgl/jam lahir bayi ada di baris input (bukan di newForm) → tombol jam tersendiri.
    public function setNowBayiLahir(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->bayiLahir = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | BARIS BAYI (tabel entri — kelahiran kembar / gemelli)
     =============================== */
    private function bayiKosong(): array
    {
        return [
            'lahir'            => '',   // tgl+jam lahir (d/m/Y H:i:s)
            'jenisKelamin'     => '',   // Laki-laki | Perempuan
            'keadaan'          => '',   // Hidup | Mati
            'bb'               => '',   // gr
            'pb'               => '',   // cm
            'apgar'            => '',   // mis 7-8-9
            'resusitasi'       => '',   // Ya | Tidak
            'ukKepalaBt'       => '',   // cm
            'ukKepalaBp'       => '',   // cm
            'ukKepalaFo'       => '',   // cm
            'ukKepalaMo'       => '',   // cm
            'ukKepalaOb'       => '',   // cm
            'caputSuksedanium' => '',
            'cephalHematoma'   => '',
            'atresiaAni'       => '',
            'lain'             => '',
            // Petugas penambah baris — di-stempel otomatis saat Tambah (pola Obat & Cairan RI).
            'petugas'          => '',   // myuser_name saat baris ditambahkan
            'petugasCode'      => '',   // myuser_code saat baris ditambahkan
        ];
    }

    /** Peta kolom bayi datar (entri sebelum rombakan) → kunci baris bayi[]. */
    private function petaBayiLegacy(): array
    {
        return [
            'bayiLahirTgl'     => 'lahir',
            'bayiJenisKelamin' => 'jenisKelamin',
            'bayiKeadaan'      => 'keadaan',
            'bayiBb'           => 'bb',
            'bayiPb'           => 'pb',
            'bayiApgar'        => 'apgar',
            'bayiResusitasi'   => 'resusitasi',
            'ukKepalaBt'       => 'ukKepalaBt',
            'ukKepalaBp'       => 'ukKepalaBp',
            'ukKepalaFo'       => 'ukKepalaFo',
            'ukKepalaMo'       => 'ukKepalaMo',
            'ukKepalaOb'       => 'ukKepalaOb',
            'caputSuksedanium' => 'caputSuksedanium',
            'cephalHematoma'   => 'cephalHematoma',
            'atresiaAni'       => 'atresiaAni',
            'bayiLain'         => 'lain',
        ];
    }

    /**
     * Baris bayi tahan data lama: sebelum rombakan, satu entri hanya memuat SATU bayi
     * dengan kolom datar berprefiks bayi... di akar entri. Entri seperti itu dibaca
     * sebagai satu baris bayi.
     */
    private function normalizeBayi(array $entry): array
    {
        if (is_array($entry['bayi'] ?? null)) {
            return array_values(
                array_map(
                    fn($baris) => array_replace(
                        $this->bayiKosong(),
                        is_array($baris) ? array_intersect_key($baris, $this->bayiKosong()) : [],
                    ),
                    $entry['bayi'],
                ),
            );
        }

        $legacy = $this->bayiKosong();
        foreach ($this->petaBayiLegacy() as $fieldLama => $kunciBaris) {
            $legacy[$kunciBaris] = (string) ($entry[$fieldLama] ?? '');
        }

        return collect($legacy)->contains(fn($nilai) => filled($nilai)) ? [$legacy] : [];
    }

    /** Baris bayi satu entri — dipakai tabel form, detail expand & cetak. */
    public function daftarBayi(array $entry): array
    {
        return $this->normalizeBayi($entry);
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahBayi(): bool
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return false;
        }

        // validate() didahulukan supaya kolom kosong tetap ditandai merah.
        $this->validateWithToast(
            [
                'bayiLahir' => ['required', 'string', 'date_format:d/m/Y H:i:s'],
                'bayiJenisKelamin' => ['nullable', 'string', 'in:Laki-laki,Perempuan'],
                'bayiKeadaan' => ['nullable', 'string', 'in:Hidup,Mati'],
                'bayiBb' => ['nullable', 'numeric', 'min:0'],
                'bayiPb' => ['nullable', 'numeric', 'min:0'],
                'bayiApgar' => ['nullable', 'string', 'max:50'],
                'bayiResusitasi' => ['nullable', 'string', 'in:Ya,Tidak'],
                'bayiUkKepalaBt' => ['nullable', 'numeric', 'min:0'],
                'bayiUkKepalaBp' => ['nullable', 'numeric', 'min:0'],
                'bayiUkKepalaFo' => ['nullable', 'numeric', 'min:0'],
                'bayiUkKepalaMo' => ['nullable', 'numeric', 'min:0'],
                'bayiUkKepalaOb' => ['nullable', 'numeric', 'min:0'],
                'bayiCaputSuksedanium' => ['nullable', 'string', 'max:100'],
                'bayiCephalHematoma' => ['nullable', 'string', 'max:100'],
                'bayiAtresiaAni' => ['nullable', 'string', 'max:100'],
                'bayiLain' => ['nullable', 'string', 'max:255'],
            ],
            [
                'bayiLahir.date_format' => 'Lahir — Tgl / Jam harus berformat dd/mm/yyyy HH:mm:ss.',
                'bayiLahir.required' => ':attribute wajib diisi.',
                'bayiJenisKelamin.in' => ':attribute tidak valid.',
                'bayiKeadaan.in' => ':attribute tidak valid.',
                'bayiResusitasi.in' => ':attribute tidak valid.',
                'bayiBb.numeric' => ':attribute harus berupa angka.',
                'bayiBb.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiPb.numeric' => ':attribute harus berupa angka.',
                'bayiPb.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiUkKepalaBt.numeric' => ':attribute harus berupa angka.',
                'bayiUkKepalaBt.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiUkKepalaBp.numeric' => ':attribute harus berupa angka.',
                'bayiUkKepalaBp.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiUkKepalaFo.numeric' => ':attribute harus berupa angka.',
                'bayiUkKepalaFo.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiUkKepalaMo.numeric' => ':attribute harus berupa angka.',
                'bayiUkKepalaMo.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiUkKepalaOb.numeric' => ':attribute harus berupa angka.',
                'bayiUkKepalaOb.min' => ':attribute tidak boleh kurang dari 0.',
                'bayiApgar.max' => ':attribute maksimal :max karakter.',
                'bayiCaputSuksedanium.max' => ':attribute maksimal :max karakter.',
                'bayiCephalHematoma.max' => ':attribute maksimal :max karakter.',
                'bayiAtresiaAni.max' => ':attribute maksimal :max karakter.',
                'bayiLain.max' => ':attribute maksimal :max karakter.',
            ],
            [
                'bayiLahir' => 'Lahir — Tgl / Jam',
                'bayiJenisKelamin' => 'Jenis Kelamin',
                'bayiKeadaan' => 'Keadaan',
                'bayiBb' => 'Berat',
                'bayiPb' => 'Panjang',
                'bayiApgar' => 'APGAR Score',
                'bayiResusitasi' => 'Resusitasi',
                'bayiUkKepalaBt' => 'Ukuran Kepala BT',
                'bayiUkKepalaBp' => 'Ukuran Kepala BP',
                'bayiUkKepalaFo' => 'Ukuran Kepala FO',
                'bayiUkKepalaMo' => 'Ukuran Kepala MO',
                'bayiUkKepalaOb' => 'Ukuran Kepala OB',
                'bayiCaputSuksedanium' => 'Caput Suksedanium',
                'bayiCephalHematoma' => 'Cephal Hematoma',
                'bayiAtresiaAni' => 'Atresia Ani',
                'bayiLain' => 'Bayi — Lain-lain',
            ],
        );

        // Jam lahir saja belum berarti ada data bayi — jangan sampai baris kosong ikut tersimpan.
        if (!$this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal satu data bayi selain waktu lahir.');
            return false;
        }

        $bayiBaru = [
            'lahir'            => $this->bayiLahir,
            'jenisKelamin'     => $this->bayiJenisKelamin,
            'keadaan'          => $this->bayiKeadaan,
            'bb'               => $this->bayiBb,
            'pb'               => $this->bayiPb,
            'apgar'            => $this->bayiApgar,
            'resusitasi'       => $this->bayiResusitasi,
            'ukKepalaBt'       => $this->bayiUkKepalaBt,
            'ukKepalaBp'       => $this->bayiUkKepalaBp,
            'ukKepalaFo'       => $this->bayiUkKepalaFo,
            'ukKepalaMo'       => $this->bayiUkKepalaMo,
            'ukKepalaOb'       => $this->bayiUkKepalaOb,
            'caputSuksedanium' => $this->bayiCaputSuksedanium,
            'cephalHematoma'   => $this->bayiCephalHematoma,
            'atresiaAni'       => $this->bayiAtresiaAni,
            'lain'             => $this->bayiLain,
            'petugas'          => auth()->user()->myuser_name ?? '',
            'petugasCode'      => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            fn(array $rows) => [...$rows, $bayiBaru],
            'Tambah bayi lahir ' . $this->bayiLahir,
            'Data bayi tersimpan.',
        );
        if ($tersimpan) {
            $this->resetBayiInput();
        }

        return $tersimpan;
    }

    public function hapusBayi(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $barisDihapus = $this->normalizeBayi($this->newForm)[$index] ?? null;
        if (!$barisDihapus) {
            return;
        }

        // Dicocokkan lewat ISI baris, bukan nomor urut: petugas lain bisa baru saja mengubah daftarnya.
        $this->simpanPerubahanBaris(
            function (array $rows) use ($barisDihapus) {
                $posisi = array_search($barisDihapus, $rows);
                if ($posisi !== false) {
                    unset($rows[$posisi]);
                }
                return array_values($rows);
            },
            'Hapus bayi lahir ' . (($barisDihapus['lahir'] ?? '') ?: '-'),
            'Data bayi dihapus.',
        );
    }

    /** Tambah/hapus baris langsung tersimpan sebagai draft; isian lain di formulir ikut tersimpan. */
    private function simpanPerubahanBaris(callable $ubahRows, string $logVerb, string $pesan): bool
    {
        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, $logVerb, $ubahRows);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan data bayi: ' . $e->getMessage());
            return false;
        }

        $this->editingKey = $key;
        $this->dispatch('laporan-persalinan-ugd-bersih');
        $this->dispatch('toast', type: 'success', message: $pesan);

        return true;
    }

    /** Tombol × di kotak isian. */
    public function batalBayi(): void
    {
        $this->resetBayiInput();
        $this->resetValidation();
    }

    private function resetBayiInput(): void
    {
        $this->bayiLahir = '';
        $this->bayiJenisKelamin = '';
        $this->bayiKeadaan = '';
        $this->bayiBb = '';
        $this->bayiPb = '';
        $this->bayiApgar = '';
        $this->bayiResusitasi = '';
        $this->bayiUkKepalaBt = '';
        $this->bayiUkKepalaBp = '';
        $this->bayiUkKepalaFo = '';
        $this->bayiUkKepalaMo = '';
        $this->bayiUkKepalaOb = '';
        $this->bayiCaputSuksedanium = '';
        $this->bayiCephalHematoma = '';
        $this->bayiAtresiaAni = '';
        $this->bayiLain = '';
    }

    /**
     * Data lama menyimpan TD Kala IV gabungan "120/80" — pecah ke sistolik/diastolik.
     * $sumber = entri asli (boleh masih memuat kalaIvTd).
     */
    private function pecahTdLegacy(array $form, array $sumber): array
    {
        if (blank($form['kalaIvSistolik'] ?? null) && blank($form['kalaIvDiastolik'] ?? null) && filled($sumber['kalaIvTd'] ?? null)) {
            [$tdSistolik, $tdDiastolik] = array_pad(explode('/', (string) $sumber['kalaIvTd'], 2), 2, '');
            $form['kalaIvSistolik'] = trim($tdSistolik);
            $form['kalaIvDiastolik'] = trim($tdDiastolik);
        }
        return $form;
    }

    /** TD Kala IV siap tampil "120/80" — tahan entri lama (kalaIvTd gabungan). */
    public function tdKalaIv(array $entry): string
    {
        $pecah = $this->pecahTdLegacy(
            [
                'kalaIvSistolik' => $entry['kalaIvSistolik'] ?? '',
                'kalaIvDiastolik' => $entry['kalaIvDiastolik'] ?? '',
            ],
            $entry,
        );

        if (blank($pecah['kalaIvSistolik']) && blank($pecah['kalaIvDiastolik'])) {
            return '-';
        }

        return ($pecah['kalaIvSistolik'] ?: '-') . '/' . ($pecah['kalaIvDiastolik'] ?: '-');
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    // Entri dianggap FINAL/terkunci bila flag finalized true; entri lama (tanpa flag) yang sudah
    // ada TTD (nama penanda) dianggap final (kompatibilitas data lama).
    public function entryIsFinal(array $entri): bool
    {
        return array_key_exists('finalized', $entri) ? (bool) $entri['finalized'] : !empty($entri['ttd']);
    }

    // Susun array entri dari state form. $key = createdAt (kunci stabil); $finalized = status kunci.
    private function buildEntry(string $key, bool $finalized): array
    {
        return [
            'jenisPartus'      => $this->newForm['jenisPartus'] ?? '',
            'indikasi'         => $this->newForm['indikasi'] ?? '',
            'uraianTindakan'         => $this->newForm['uraianTindakan'] ?? '',
            'bayi'             => $this->normalizeBayi($this->newForm),
            'plasentaLahirTgl' => $this->newForm['plasentaLahirTgl'] ?? '',
            'plasentaCara'     => $this->newForm['plasentaCara'] ?? '',
            'plasentaJenis'    => $this->newForm['plasentaJenis'] ?? '',
            'plasentaBerat'    => $this->newForm['plasentaBerat'] ?? '',
            'plasentaDiameter' => $this->newForm['plasentaDiameter'] ?? '',
            'taliPusatInsersi' => $this->newForm['taliPusatInsersi'] ?? '',
            'taliPusatPanjang' => $this->newForm['taliPusatPanjang'] ?? '',
            'selaputKeadaan'   => $this->newForm['selaputKeadaan'] ?? '',
            'selaputRobekan'   => $this->newForm['selaputRobekan'] ?? '',
            'selaputLain'      => $this->newForm['selaputLain'] ?? '',
            'lukaPerineum'     => $this->newForm['lukaPerineum'] ?? '',
            'episiotomi'       => $this->newForm['episiotomi'] ?? '',
            'rupturaPerinei'   => $this->newForm['rupturaPerinei'] ?? '',
            'lukaVagina'       => $this->newForm['lukaVagina'] ?? '',
            'lukaServiks'      => $this->newForm['lukaServiks'] ?? '',
            'kalaIvHb'         => $this->newForm['kalaIvHb'] ?? '',
            'kalaIvSuhu'       => $this->newForm['kalaIvSuhu'] ?? '',
            'kalaIvSistolik'   => $this->newForm['kalaIvSistolik'] ?? '',
            'kalaIvDiastolik'  => $this->newForm['kalaIvDiastolik'] ?? '',
            'kalaIvNadi'       => $this->newForm['kalaIvNadi'] ?? '',
            'kalaIvRr'         => $this->newForm['kalaIvRr'] ?? '',
            'kalaIvTfu'        => $this->newForm['kalaIvTfu'] ?? '',
            'kalaIvKontraksi'  => $this->newForm['kalaIvKontraksi'] ?? '',
            'perdarahanKalaIii' => $this->newForm['perdarahanKalaIii'] ?? '',
            'perdarahanKalaIv' => $this->newForm['perdarahanKalaIv'] ?? '',
            'imdDilakukan'     => $this->newForm['imdDilakukan'] ?? '',
            'imdTglJam'        => $this->newForm['imdTglJam'] ?? '',
            'imdDurasiMenit'   => $this->newForm['imdDurasiMenit'] ?? '',
            'imdAlasanTidak'   => $this->newForm['imdAlasanTidak'] ?? '',
            'rawatGabung'      => $this->newForm['rawatGabung'] ?? '',
            'asiKonseling'     => $this->newForm['asiKonseling'] ?? '',
            'pmkDilakukan'     => $this->newForm['pmkDilakukan'] ?? '',
            'ttd'              => $this->newForm['ttd'] ?? '',
            'ttdCode'          => $this->newForm['ttdCode'] ?? '',
            'ttdDate'          => $this->newForm['ttdDate'] ?? '',
            'createdAt'        => $key,
            'finalized'        => $finalized,
        ];
    }

    // Cek: minimal uraian tindakan / jenis partus terisi ATAU sudah ada satu baris bayi.
    private function adaIntiPersalinan(): bool
    {
        return filled($this->newForm['jenisPartus'] ?? null) || filled($this->newForm['uraianTindakan'] ?? null) || count($this->normalizeBayi($this->newForm)) > 0;
    }

    // Simpan entri (add/update by createdAt) dengan status $finalized. Dipakai draft & kunci.
    // Data bayi SELALU diambil dari DB (bukan dari layar) lalu diubah lewat $ubahRows, supaya
    // baris yang baru ditambahkan petugas lain di lembar yang sama tidak tertimpa.
    private function persistEntry(string $key, bool $finalized, string $logVerb, ?callable $ubahRows = null): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb, $ubahRows) {
            $this->lockUGDRow($this->rjNo);

            $fresh = $this->findDataUGD($this->rjNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($fresh[$this->jsonKey]) || !is_array($fresh[$this->jsonKey])) {
                $fresh[$this->jsonKey] = [];
            }

            $list = $fresh[$this->jsonKey];
            $idx = collect($list)->search(fn($it) => ($it['createdAt'] ?? '') === $key);
            if ($idx === false && $this->editingKey) {
                throw new \RuntimeException('Lembar ini sudah dihapus petugas lain, simpan dibatalkan.');
            }
            $tersimpan = $idx === false ? [] : $this->normalizeBayi($list[$idx]);
            $entry['bayi'] = $ubahRows ? $ubahRows($tersimpan) : $tersimpan;
            if ($idx === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$idx] = $entry;
            }
            $fresh[$this->jsonKey] = array_values($list);

            $this->updateJsonUGD((int) $this->rjNo, $fresh);
            $this->muatDariDokumen($fresh);
            $this->newForm['bayi'] = $entry['bayi'];

            $this->appendAdminLogUGD((int) $this->rjNo, $logVerb . ' Laporan Persalinan — ' . (($entry['jenisPartus'] ?? '') ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
    }

    /** Baris di kolom entri yang belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        return collect([
            $this->bayiJenisKelamin,
            $this->bayiKeadaan,
            $this->bayiBb,
            $this->bayiPb,
            $this->bayiApgar,
            $this->bayiResusitasi,
            $this->bayiUkKepalaBt,
            $this->bayiUkKepalaBp,
            $this->bayiUkKepalaFo,
            $this->bayiUkKepalaMo,
            $this->bayiUkKepalaOb,
            $this->bayiCaputSuksedanium,
            $this->bayiCephalHematoma,
            $this->bayiAtresiaAni,
            $this->bayiLain,
        ])->contains(fn($isian) => filled($isian));
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa wajib TTD)
     =============================== */
    #[On('simpan-laporan-persalinan-ugd')]
    public function saveDraft(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Masih ada baris yang diketik tapi belum tersimpan. Tekan Enter di kolom terakhir, atau kosongkan dengan tombol ×.');
            return;
        }
        if (!$this->adaIntiPersalinan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi Uraian Tindakan, Jenis Partus, atau tambahkan minimal satu baris data bayi.');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD PETUGAS = FINALIZE (kunci entri)
     | Stempel nama user login + tgl/jam → kunci entri.
     =============================== */
    public function ttdSaya(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if ($this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Masih ada baris yang diketik tapi belum tersimpan. Tekan Enter di kolom terakhir, atau kosongkan dengan tombol ×.');
            return;
        }
        if (!$this->adaIntiPersalinan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi Uraian Tindakan, Jenis Partus, atau tambahkan minimal satu baris data bayi sebelum TTD.');
            return;
        }

        // Stempel TTD petugas = user login.
        $this->newForm['ttd']     = auth()->user()->myuser_name ?? '';
        $this->newForm['ttdCode'] = auth()->user()->myuser_code ?? '';
        $this->newForm['ttdDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Laporan persalinan ditandatangani & terkunci.');

            // SATUSEHAT: data persalinan ibu (INC) ke antrean sesudah TTD — hanya bila Encounter UGD sudah terkirim.
            $encounterSatuSehatUgdAda = !empty(($this->findDataUGD($this->rjNo) ?? [])['satusehat']['encounterId'] ?? null);
            if ($encounterSatuSehatUgdAda && !AntreanSatuSehat::jadwalkanKirimUgd((string) $this->rjNo, 'persalinan', 60)) {
                $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tidak terjangkau — kirim Persalinan lewat menu Kirim Satu Sehat UGD.');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    /** Batalkan TTD pada form (saat draft/edit, sebelum finalize benar-benar tersimpan). */
    public function hapusTtd(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['ttd']     = '';
        $this->newForm['ttdCode'] = '';
        $this->newForm['ttdDate'] = '';
    }

    /* ===============================
     | BUKA KUNCI (Gate ugd.dokumen.bukaKunci) — cabut TTD petugas, entri kembali Draft.
     =============================== */
    public function bukaKunci(string $createdAt): void
    {
        if (!auth()->user()?->can('ugd.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $list = is_array($fresh[$this->jsonKey] ?? null) ? $fresh[$this->jsonKey] : [];
                $index = collect($list)->search(fn($item) => ($item['createdAt'] ?? '') === $createdAt);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $list[$index]['finalized'] = false;
                $list[$index]['ttd'] = '';
                $list[$index]['ttdCode'] = '';
                $list[$index]['ttdDate'] = '';
                $fresh[$this->jsonKey] = array_values($list);

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogUGD((int) $this->rjNo, 'Buka kunci Laporan Tindakan Persalinan (' . $createdAt . ') oleh ' . $pembukaKunci . ' — TTD petugas dicabut', 'MR');
            });

            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }
            $this->incrementVersion('modal-laporan-persalinan-ugd');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD petugas dicabut, entri kembali Draft.');
        } catch (\RuntimeException $exception) {
            $this->dispatch('toast', type: 'error', message: $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $exception->getMessage());
        }
    }

    /* ===============================
     | EDIT / LIHAT / BATAL entri
     =============================== */
    // Muat 1 entri ke formulir (dipakai edit draft & lihat entri terkunci). TANPA TTD gambar.
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        foreach ($this->newForm as $field => $bawaan) {
            $this->newForm[$field] = $entry[$field] ?? (is_array($bawaan) ? [] : '');
        }
        // Entri lama = satu bayi datar (tanpa 'bayi') → dibaca jadi satu baris bayi.
        $this->newForm['bayi'] = $this->normalizeBayi($entry);
        // Entri lama menyimpan TD Kala IV gabungan "120/80".
        $this->newForm = $this->pecahTdLegacy($this->newForm, $entry);
        $this->resetBayiInput();
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-laporan-persalinan-ugd');
    }

    public function editEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }
        if ($this->entryIsFinal($entry)) {
            $this->dispatch('toast', type: 'warning', message: 'Entri sudah terkunci, tidak dapat diedit.');
            return;
        }

        $this->viewOnly = false;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Draft dimuat untuk dilanjutkan.');
        $this->bukaFormulir();
    }

    // Lihat entri terkunci: muat ke formulir dalam mode read-only.
    public function viewEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }

        $this->viewOnly = true;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri terkunci (hanya lihat).');
        $this->bukaFormulir();
    }

    public function cancelEdit(): void
    {
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-laporan-persalinan-ugd');
    }

    private function resetNewForm(): void
    {
        foreach ($this->newForm as $field => $bawaan) {
            $this->newForm[$field] = is_array($bawaan) ? [] : '';
        }
        $this->resetBayiInput();
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->entriList = [];
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
    }

    /* ===============================
     | HAPUS entri (final atau draft)
     =============================== */
    public function hapus(string $createdAt): void
    {
        if (!auth()->user()?->can('ugd.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $fresh[$this->jsonKey] = collect($fresh[$this->jsonKey] ?? [])
                    ->reject(fn($entri) => ($entri['createdAt'] ?? null) === $createdAt)
                    ->values()
                    ->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Laporan Persalinan — ' . $createdAt, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);

            // Jika entri yang dihapus sedang di form, kosongkan form.
            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-laporan-persalinan-ugd');
            $this->dispatch('toast', type: 'success', message: 'Entri dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK (per-ENTRI: 1 laporan = 1 lembar)
     =============================== */
    public function cetak(string $createdAt)
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->entriList)->firstWhere('createdAt', $createdAt);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Data laporan persalinan tidak ditemukan.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')
                ->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $pasienData = $this->findDataMasterPasien($this->regNo ?? '');
            $pasien = $pasienData['pasien'] ?? [];

            if (!empty($pasien['tglLahir'])) {
                try {
                    $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])
                        ->diff(Carbon::now(config('app.timezone')))->format('%y Thn, %m Bln %d Hr');
                } catch (\Throwable) {
                    $pasien['thn'] = '-';
                }
            }

            // TTD (myuser_code -> myuser_ttd_image) untuk stempel di cetakan
            $ttdPath = null;
            $ttdCode = $entry['ttdCode'] ?? null;
            if ($ttdCode) {
                $ttdImg = DB::table('users')->where('myuser_code', $ttdCode)->value('myuser_ttd_image');
                if (!empty($ttdImg) && file_exists(TtdUser::pathBerkas($ttdImg))) {
                    $ttdPath = TtdUser::pathBerkas($ttdImg);
                }
            }

            $data = array_merge($pasien, [
                'ttdPath'      => $ttdPath,
                'dataRi'       => $this->findDataUGD($this->rjNo) ?: [],
                'form'         => $entry,
                'identitasRs'  => $identitasRs,
                'tglCetak'     => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.laporan-persalinan-ri.cetak-laporan-persalinan-ri-print', ['data' => $data])->setPaper('A4');

            return response()->streamDownload(fn() => print $pdf->output(), 'laporan-persalinan-ugd-' . ($pasien['regNo'] ?? $this->rjNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php $lpCount = count($entriList ?? []); @endphp
    <x-modul-dokumen.kartu judul="Laporan Tindakan Persalinan"
        :jumlah="$lpCount"
        satuan="entri"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$rjNo || $isFormLocked">
        <x-slot:deskripsi>Laporan tindakan persalinan (RM 44.c) — jenis partus, data bayi &amp; APGAR, plasenta, tali pusat, selaput janin, perlukaan jalan lahir, Kala IV, serta IMD/Rawat Gabung/ASI (PONEK/Prognas 1). Diisi Dokter.</x-slot:deskripsi>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Tgl / Jam', 'Jenis Partus', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center']">
                        @forelse (collect($entriList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entry)
                            @php
                                $isFinal = $this->entryIsFinal($entry);
                                $rowKey = $entry['createdAt'] ?? '';
                                $daftarBayi = $this->daftarBayi($entry);
                            @endphp
                            {{-- Semua baris mulai TERTUTUP: daftar dipakai untuk MEMILIH entri, bukan
                                 membacanya. Baris teratas yang terbuka sendiri bikin grid langsung panjang. --}}
                            <tbody wire:key="laporan-persalinan-ugd-entri-{{ $rowKey ?: $loop->index }}" x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                                <tr @click="open = !open"
                                    class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800 {{ $editingKey && $editingKey === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                    <td class="px-2 py-3 text-center align-middle">
                                        <svg class="w-4 h-4 mx-auto transition-transform text-muted" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </td>
                                    <td class="px-4 py-3 font-semibold align-middle text-ink dark:text-gray-100">
                                        {{ $rowKey ?: '-' }}
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        {{ ($entry['jenisPartus'] ?? '') ?: '-' }}
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle">
                                        <x-modul-dokumen.status-entri :final="$isFinal" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                        <x-modul-dokumen.aksi-entri jalur="ugd" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                            judulLihat="Lihat detail (read-only)"
                                            judulBukaKunci="Buka Kunci Laporan Tindakan Persalinan"
                                            pesanBukaKunci="TTD petugas akan dicabut & entri kembali menjadi Draft — proses TTD diulang dari awal. Lanjutkan?"
                                            konfirmasiHapus="Yakin hapus laporan persalinan ini?" />
                                    </td>
                                </tr>

                                {{-- DETAIL (expand) --}}
                                <tr x-show="open" x-cloak>
                                    <td colspan="6" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                        <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                            @if (filled($entry['uraianTindakan'] ?? null))
                                                <div class="md:col-span-2">
                                                    <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Uraian Tindakan</dt>
                                                    <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ $entry['uraianTindakan'] }}</dd>
                                                </div>
                                            @endif
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jenis Partus</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['jenisPartus'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Indikasi</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['indikasi'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Bayi ({{ count($daftarBayi) }})</dt>
                                                <dd class="mt-1 overflow-x-auto rounded-2xl">
                                                    <table class="ds-table">
                                                        <thead>
                                                            <tr>
                                                                <th class="ds-c w-10">No</th>
                                                                <th class="w-48">Lahir &amp; Petugas</th>
                                                                <th>Kondisi Bayi</th>
                                                                <th>Ukuran Kepala</th>
                                                                <th>Temuan</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            @forelse ($daftarBayi as $nomor => $baris)
                                                                <tr>
                                                                    <td class="ds-c ds-td-meta">{{ $nomor + 1 }}</td>
                                                                    <td>
                                                                        <div class="ds-td-strong !text-base">{{ ($baris['lahir'] ?? '') ?: '-' }}</div>
                                                                        <div class="ds-td-meta !text-sm">{{ ($baris['petugas'] ?? '') ?: '-' }}</div>
                                                                    </td>
                                                                    <td>
                                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                                            'JK' => $baris['jenisKelamin'] ?? '',
                                                                            'Keadaan' => $baris['keadaan'] ?? '',
                                                                            'BB' => [$baris['bb'] ?? '', 'gr'],
                                                                            'PB' => [$baris['pb'] ?? '', 'cm'],
                                                                            'APGAR' => $baris['apgar'] ?? '',
                                                                            'Resusitasi' => $baris['resusitasi'] ?? '',
                                                                        ]" />
                                                                    </td>
                                                                    <td>
                                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                                            'BT' => [$baris['ukKepalaBt'] ?? '', 'cm'],
                                                                            'BP' => [$baris['ukKepalaBp'] ?? '', 'cm'],
                                                                            'FO' => [$baris['ukKepalaFo'] ?? '', 'cm'],
                                                                            'MO' => [$baris['ukKepalaMo'] ?? '', 'cm'],
                                                                            'OB' => [$baris['ukKepalaOb'] ?? '', 'cm'],
                                                                        ]" />
                                                                    </td>
                                                                    <td>
                                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                                            'Caput' => $baris['caputSuksedanium'] ?? '',
                                                                            'Cephal' => $baris['cephalHematoma'] ?? '',
                                                                            'Atresia Ani' => $baris['atresiaAni'] ?? '',
                                                                            'Lain' => $baris['lain'] ?? '',
                                                                        ]" />
                                                                    </td>
                                                                </tr>
                                                            @empty
                                                                <x-baris-kosong :kolom="5" :rapat="true" pesan="Belum ada data bayi." />
                                                            @endforelse
                                                        </tbody>
                                                    </table>
                                                </dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Plasenta Lahir — Tgl / Jam</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['plasentaLahirTgl'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Plasenta — Cara / Jenis</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['plasentaCara'] ?? '') ?: '-' }} / {{ ($entry['plasentaJenis'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Plasenta — Berat / Diameter</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['plasentaBerat'] ?? '') ?: '-' }} gr / {{ ($entry['plasentaDiameter'] ?? '') ?: '-' }} cm</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tali Pusat — Insersi / Panjang</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['taliPusatInsersi'] ?? '') ?: '-' }} / {{ ($entry['taliPusatPanjang'] ?? '') ?: '-' }} cm</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Selaput Janin — Keadaan</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['selaputKeadaan'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Selaput Janin — Robekan</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['selaputRobekan'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Selaput Janin — Lain-lain</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['selaputLain'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Luka Perineum</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['lukaPerineum'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Episiotomi</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['episiotomi'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Ruptura Perinei</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['rupturaPerinei'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Luka Vagina / Serviks</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['lukaVagina'] ?? '') ?: '-' }} / {{ ($entry['lukaServiks'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Kala IV — Hb (g/dL) / Suhu (°C)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['kalaIvHb'] ?? '') ?: '-' }} / {{ ($entry['kalaIvSuhu'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Kala IV — TD (mmHg) / Nadi / RR (x/mnt)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $this->tdKalaIv($entry) }} / {{ ($entry['kalaIvNadi'] ?? '') ?: '-' }} / {{ ($entry['kalaIvRr'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Kala IV — TFU / Kontraksi</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['kalaIvTfu'] ?? '') ?: '-' }} / {{ ($entry['kalaIvKontraksi'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Perdarahan Kala III / IV (cc)</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['perdarahanKalaIii'] ?? '') ?: '-' }} / {{ ($entry['perdarahanKalaIv'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">IMD Dilakukan [akr]</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['imdDilakukan'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">IMD — Tgl / Jam / Durasi [akr]</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['imdTglJam'] ?? '') ?: '-' }} / {{ ($entry['imdDurasiMenit'] ?? '') ?: '-' }} mnt</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Alasan bila IMD tidak [akr]</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['imdAlasanTidak'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Rawat Gabung [akr]</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['rawatGabung'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Konseling ASI [akr]</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['asiKonseling'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">PMK (Metode Kanguru) [akr]</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['pmkDilakukan'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                                <dd class="mt-0.5">
                                                    <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" :waktu="$entry['ttdDate'] ?? '-'" gaya="biasa" />
                                                </dd>
                                            </div>
                                        </dl>
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <x-modul-dokumen.baris-kosong :kolom="6" />
                        @endforelse
        </x-modul-dokumen.tabel-daftar>

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="laporan-persalinan-ugd" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="laporan-persalinan-ugd" wireKey="laporan-persalinan-ugd-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Laporan Tindakan Persalinan', 'saveEvent' => 'simpan-laporan-persalinan-ugd']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:laporan-persalinan-ugd-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
             wire:key="{{ $this->renderKey('modal-laporan-persalinan-ugd', [$rjNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Laporan Tindakan Persalinan"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                RM 44.c — kebidanan (VK). Tiap entri = 1 laporan. Diisi Dokter.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="laporan-persalinan-display-pasien-{{ $rjNo }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                    @if ($isFormLocked)
                        <div class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Mode tampilan saja (read-only) — pasien sudah pulang / form terkunci.
                        </div>
                    @endif

                    @if ($viewOnly)
                        <x-modul-dokumen.banner jenis="lihat" />
                    @elseif ($editingKey && !$isFormLocked)
                        <x-modul-dokumen.banner jenis="lanjut" />
                    @endif

                    {{-- ── FORM ENTRI ── --}}
                    <fieldset @disabled($formReadOnly) class="min-w-0 space-y-4">

                        {{-- Uraian Tindakan — kotak bebas besar di atas formulir kertas (narasi jalannya tindakan persalinan) --}}

                        <x-border-form title="Uraian Tindakan Persalinan">

                            <x-textarea wire:model="newForm.uraianTindakan" rows="6" class="w-full"

                                placeholder="Tuliskan jalannya tindakan persalinan: pembukaan, his, pimpinan persalinan, tindakan yang dilakukan, temuan, dsb." />

                        </x-border-form>

                        {{-- 1. Jenis Partus --}}
                        <x-border-form title="1. Jenis Partus">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label value="Jenis Partus" />
                                    <x-select-input wire:model="newForm.jenisPartus" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Partus Spontan">Partus Spontan</option>
                                        <option value="Partus Buatan">Partus Buatan</option>
                                    </x-select-input>
                                </div>
                                <div>
                                    <x-input-label value="Indikasi" />
                                    <x-text-input wire:model="newForm.indikasi" class="w-full mt-1" placeholder="Indikasi tindakan" />
                                </div>
                            </div>
                        </x-border-form>

                        {{-- 2. Bayi — entri berulang (kelahiran kembar / gemelli). Kotak isian di atas,
                             tabel hanya berisi bayi tersimpan. --}}
                        <x-border-form title="2. Bayi">
                            <div class="space-y-3">
                                @if (!$formReadOnly)
                                    <x-modul-dokumen.kotak-entri simpan="tambahBayi" batal="batalBayi" wire:key="laporan-persalinan-bayi-entri"
                                        class="grid-cols-2 sm:grid-cols-4 min-[1360px]:grid-cols-[repeat(24,minmax(0,1fr))]">
                                        <div class="col-span-2 min-[1360px]:col-span-5">
                                            <x-input-label value="Lahir (tgl & jam)" required class="whitespace-nowrap" />
                                            <div class="flex gap-1 mt-1">
                                                <x-text-input wire:model="bayiLahir" x-on:keydown.enter="if (!$el.value.trim()) $wire.setNowBayiLahir()" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('bayiLahir')" class="w-full !px-2" />
                                                <x-now-button wire:click="setNowBayiLahir" x-on:click="fokus(1)" class="!p-2 shrink-0" />
                                            </div>
                                            <x-input-error :messages="$errors->get('bayiLahir')" class="mt-1" />
                                        </div>
                                        <div class="min-[1360px]:col-span-4">
                                            <x-input-label value="Jenis Kelamin" class="whitespace-nowrap" />
                                            <x-select-input wire:model="bayiJenisKelamin" :error="$errors->has('bayiJenisKelamin')" class="mt-1 !pl-2 !pr-8">
                                                <option value="">— pilih —</option>
                                                <option value="Laki-laki">Laki-laki</option>
                                                <option value="Perempuan">Perempuan</option>
                                            </x-select-input>
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="Keadaan" class="whitespace-nowrap" />
                                            <x-select-input wire:model="bayiKeadaan" :error="$errors->has('bayiKeadaan')" class="mt-1 !pl-2 !pr-8">
                                                <option value="">— pilih —</option>
                                                <option value="Hidup">Hidup</option>
                                                <option value="Mati">Mati</option>
                                            </x-select-input>
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="BB (gr)" class="whitespace-nowrap" />
                                            <x-text-input type="number" wire:model="bayiBb" :error="$errors->has('bayiBb')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="PB (cm)" class="whitespace-nowrap" />
                                            <x-text-input type="number" wire:model="bayiPb" :error="$errors->has('bayiPb')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="APGAR" class="whitespace-nowrap" />
                                            <x-text-input placeholder="7-8-9" wire:model="bayiApgar" :error="$errors->has('bayiApgar')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="Resusitasi" class="whitespace-nowrap" />
                                            <x-select-input wire:model="bayiResusitasi" :error="$errors->has('bayiResusitasi')" class="mt-1 !pl-2 !pr-8">
                                                <option value="">— pilih —</option>
                                                <option value="Ya">Ya</option>
                                                <option value="Tidak">Tidak</option>
                                            </x-select-input>
                                        </div>
                                        <div class="min-[1360px]:col-span-2">
                                            <x-input-label value="BT (cm)" class="whitespace-nowrap" />
                                            <x-text-input type="number" step="0.1" title="Ukuran kepala Bitemporalis" wire:model="bayiUkKepalaBt" :error="$errors->has('bayiUkKepalaBt')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-2">
                                            <x-input-label value="BP (cm)" class="whitespace-nowrap" />
                                            <x-text-input type="number" step="0.1" title="Ukuran kepala Biparietalis" wire:model="bayiUkKepalaBp" :error="$errors->has('bayiUkKepalaBp')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-2">
                                            <x-input-label value="FO (cm)" class="whitespace-nowrap" />
                                            <x-text-input type="number" step="0.1" title="Ukuran kepala Fronto-Occipitalis" wire:model="bayiUkKepalaFo" :error="$errors->has('bayiUkKepalaFo')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-2">
                                            <x-input-label value="MO (cm)" class="whitespace-nowrap" />
                                            <x-text-input type="number" step="0.1" title="Ukuran kepala Mento-Occipitalis" wire:model="bayiUkKepalaMo" :error="$errors->has('bayiUkKepalaMo')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-2">
                                            <x-input-label value="OB (cm)" class="whitespace-nowrap" />
                                            <x-text-input type="number" step="0.1" title="Ukuran kepala Sub-Occipito-Bregmatika" wire:model="bayiUkKepalaOb" :error="$errors->has('bayiUkKepalaOb')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-4">
                                            <x-input-label value="Caput Suksedanium" class="whitespace-nowrap" />
                                            <x-text-input title="Caput Suksedanium" wire:model="bayiCaputSuksedanium" :error="$errors->has('bayiCaputSuksedanium')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="Cephal Hematoma" class="whitespace-nowrap" />
                                            <x-text-input wire:model="bayiCephalHematoma" :error="$errors->has('bayiCephalHematoma')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="Atresia Ani" class="whitespace-nowrap" />
                                            <x-text-input wire:model="bayiAtresiaAni" :error="$errors->has('bayiAtresiaAni')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="min-[1360px]:col-span-3">
                                            <x-input-label value="Lain-lain" class="whitespace-nowrap" />
                                            <x-text-input wire:model="bayiLain" :error="$errors->has('bayiLain')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <x-slot:petunjuk>
                                            <strong>Enter</strong> = pindah kolom (di Lahir yang kosong: isi waktu sekarang). <strong>Enter</strong> di kolom Lain-lain = langsung tersimpan beserta nama petugasnya. Bayi kembar: isi satu kali per bayi.
                                        </x-slot:petunjuk>
                                    </x-modul-dokumen.kotak-entri>
                                @endif

                                <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                                    <table class="ds-table ds-table-entri">
                                        <thead>
                                            <tr>
                                                <th class="ds-c w-10">No</th>
                                                <th class="w-48">Lahir &amp; Petugas</th>
                                                <th>Kondisi Bayi</th>
                                                <th>Ukuran Kepala</th>
                                                <th>Temuan</th>
                                                <th class="ds-c w-24">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse ($newForm['bayi'] ?? [] as $nomor => $bayi)
                                                <tr wire:key="laporan-persalinan-bayi-{{ $nomor }}" class="align-top">
                                                    <td class="ds-c ds-td-meta">{{ $nomor + 1 }}</td>
                                                    <td>
                                                        <div class="ds-td-strong !text-base">{{ ($bayi['lahir'] ?? '') ?: '-' }}</div>
                                                        <div class="ds-td-meta !text-sm">{{ ($bayi['petugas'] ?? '') ?: '-' }}</div>
                                                    </td>
                                                    <td>
                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                            'JK' => $bayi['jenisKelamin'] ?? '',
                                                            'Keadaan' => $bayi['keadaan'] ?? '',
                                                            'BB' => [$bayi['bb'] ?? '', 'gr'],
                                                            'PB' => [$bayi['pb'] ?? '', 'cm'],
                                                            'APGAR' => $bayi['apgar'] ?? '',
                                                            'Resusitasi' => $bayi['resusitasi'] ?? '',
                                                        ]" />
                                                    </td>
                                                    <td>
                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                            'BT' => [$bayi['ukKepalaBt'] ?? '', 'cm'],
                                                            'BP' => [$bayi['ukKepalaBp'] ?? '', 'cm'],
                                                            'FO' => [$bayi['ukKepalaFo'] ?? '', 'cm'],
                                                            'MO' => [$bayi['ukKepalaMo'] ?? '', 'cm'],
                                                            'OB' => [$bayi['ukKepalaOb'] ?? '', 'cm'],
                                                        ]" />
                                                    </td>
                                                    <td>
                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                            'Caput' => $bayi['caputSuksedanium'] ?? '',
                                                            'Cephal' => $bayi['cephalHematoma'] ?? '',
                                                            'Atresia Ani' => $bayi['atresiaAni'] ?? '',
                                                            'Lain' => $bayi['lain'] ?? '',
                                                        ]" />
                                                    </td>
                                                    <td class="ds-c">
                                                        @if (!$formReadOnly)
                                                            <x-hapus-button :action="'hapusBayi(' . $nomor . ')'" title="Hapus Bayi" :message="'Yakin hapus data bayi ke-' . ($nomor + 1) . '? Data langsung terhapus dari laporan tersimpan.'" />
                                                        @else
                                                            <span class="text-muted-soft">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <x-baris-kosong :kolom="6" :rapat="true" pesan="Belum ada data bayi." />
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                                <p class="text-xs text-muted-soft">Ukuran kepala (cm): <strong>BT</strong> Bitemporalis, <strong>BP</strong> Biparietalis, <strong>FO</strong> Fronto-Occipitalis, <strong>MO</strong> Mento-Occipitalis, <strong>OB</strong> Sub-Occipito-Bregmatika.</p>
                            </div>
                        </x-border-form>

                        {{-- 3. Plasenta --}}
                        <x-border-form title="3. Plasenta">
                            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                                <div class="sm:col-span-2">
                                    <x-input-label value="Lahir — Tgl / Jam" />
                                    <div class="flex gap-1 mt-1">
                                        <x-text-input wire:model="newForm.plasentaLahirTgl" class="w-full" placeholder="dd/mm/yyyy HH:mm:ss" />
                                        <x-now-button wire:click="setNow('plasentaLahirTgl')" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Cara Lahir" />
                                    <x-select-input wire:model="newForm.plasentaCara" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Spontan">Spontan</option>
                                        <option value="Manual">Manual</option>
                                    </x-select-input>
                                </div>
                                <div>
                                    <x-input-label value="Jenis" />
                                    <x-select-input wire:model="newForm.plasentaJenis" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Lengkap">Lengkap</option>
                                        <option value="Tidak Lengkap">Tidak Lengkap</option>
                                    </x-select-input>
                                </div>
                                <div><x-input-label value="Berat (gr)" /><x-text-input type="number" wire:model="newForm.plasentaBerat" class="w-full mt-1" /></div>
                                <div><x-input-label value="Diameter (cm)" /><x-text-input type="number" wire:model="newForm.plasentaDiameter" class="w-full mt-1" /></div>
                            </div>
                        </x-border-form>

                        {{-- 4. Tali Pusat --}}
                        <x-border-form title="4. Tali Pusat">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div><x-input-label value="Insersi" /><x-text-input wire:model="newForm.taliPusatInsersi" class="w-full mt-1" placeholder="Sentral / Marginal / Velamentosa" /></div>
                                <div><x-input-label value="Panjang (cm)" /><x-text-input type="number" wire:model="newForm.taliPusatPanjang" class="w-full mt-1" /></div>
                            </div>
                        </x-border-form>

                        {{-- 5. Selaput Janin --}}
                        <x-border-form title="5. Selaput Janin">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <x-input-label value="Keadaan" />
                                    <x-select-input wire:model="newForm.selaputKeadaan" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Lengkap">Lengkap</option>
                                        <option value="Tidak Lengkap">Tidak Lengkap</option>
                                    </x-select-input>
                                </div>
                                <div><x-input-label value="Robekan" /><x-text-input wire:model="newForm.selaputRobekan" class="w-full mt-1" /></div>
                                <div><x-input-label value="Lain-lain" /><x-text-input wire:model="newForm.selaputLain" class="w-full mt-1" /></div>
                            </div>
                        </x-border-form>

                        {{-- 6. Perlukaan Jalan Lahir --}}
                        <x-border-form title="6. Perlukaan Jalan Lahir">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <div><x-input-label value="Luka Perineum" /><x-text-input wire:model="newForm.lukaPerineum" class="w-full mt-1" /></div>
                                <div>
                                    <x-input-label value="Episiotomi" />
                                    <x-select-input wire:model="newForm.episiotomi" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Ya">Ya</option>
                                        <option value="Tidak">Tidak</option>
                                    </x-select-input>
                                </div>
                                <div>
                                    <x-input-label value="Ruptura Perinei" />
                                    <x-select-input wire:model="newForm.rupturaPerinei" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Tidak">Tidak</option>
                                        <option value="Tk I">Tk I</option>
                                        <option value="Tk II">Tk II</option>
                                        <option value="Tk III">Tk III</option>
                                    </x-select-input>
                                </div>
                                <div><x-input-label value="Luka Vagina" /><x-text-input wire:model="newForm.lukaVagina" class="w-full mt-1" /></div>
                                <div><x-input-label value="Luka Serviks" /><x-text-input wire:model="newForm.lukaServiks" class="w-full mt-1" /></div>
                            </div>
                        </x-border-form>

                        {{-- 7. Kala IV --}}
                        <x-border-form title="7. Kala IV">
                            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                                <div><x-input-label value="Hb (g/dL)" /><x-text-input type="number" wire:model="newForm.kalaIvHb" class="w-full mt-1" /></div>
                                <div><x-input-label value="Suhu (°C)" /><x-text-input type="number" wire:model="newForm.kalaIvSuhu" class="w-full mt-1" /></div>
                                <div><x-input-label value="Sistolik (mmHg)" /><x-text-input type="number" wire:model="newForm.kalaIvSistolik" class="w-full mt-1" placeholder="120" /></div>
                                <div><x-input-label value="Diastolik (mmHg)" /><x-text-input type="number" wire:model="newForm.kalaIvDiastolik" class="w-full mt-1" placeholder="80" /></div>
                                <div><x-input-label value="Nadi (x/mnt)" /><x-text-input type="number" wire:model="newForm.kalaIvNadi" class="w-full mt-1" /></div>
                                <div><x-input-label value="RR (x/mnt)" /><x-text-input type="number" wire:model="newForm.kalaIvRr" class="w-full mt-1" /></div>
                                <div><x-input-label value="TFU" /><x-text-input wire:model="newForm.kalaIvTfu" class="w-full mt-1" /></div>
                                <div><x-input-label value="Kontraksi Uterus" /><x-text-input wire:model="newForm.kalaIvKontraksi" class="w-full mt-1" /></div>
                                <div><x-input-label value="Perdarahan Kala III (cc)" /><x-text-input type="number" wire:model="newForm.perdarahanKalaIii" class="w-full mt-1" /></div>
                                <div><x-input-label value="Perdarahan Kala IV (cc)" /><x-text-input type="number" wire:model="newForm.perdarahanKalaIv" class="w-full mt-1" /></div>
                            </div>
                        </x-border-form>

                        {{-- 8. IMD & Rawat Gabung (PONEK / Prognas 1) [akr] --}}
                        <x-border-form title="8. IMD, Rawat Gabung & ASI (PONEK / Prognas 1)">
                            {{-- [akr] --}}
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                {{-- [akr] --}}
                                <div>
                                    <x-input-label value="IMD Dilakukan" />
                                    <x-select-input wire:model="newForm.imdDilakukan" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Ya">Ya</option>
                                        <option value="Tidak">Tidak</option>
                                    </x-select-input>
                                </div>
                                {{-- [akr] --}}
                                <div>
                                    <x-input-label value="IMD — Tgl / Jam" />
                                    <div class="flex gap-1 mt-1">
                                        <x-text-input wire:model="newForm.imdTglJam" placeholder="dd/mm/yyyy HH:mm:ss" class="w-full" />
                                        <x-now-button wire:click="setNow('imdTglJam')" :disabled="$formReadOnly" />
                                    </div>
                                </div>
                                {{-- [akr] --}}
                                <div><x-input-label value="IMD — Durasi (menit)" /><x-text-input type="number" wire:model="newForm.imdDurasiMenit" class="w-full mt-1" /></div>
                                {{-- [akr] --}}
                                <div><x-input-label value="Alasan bila IMD tidak" /><x-text-input wire:model="newForm.imdAlasanTidak" class="w-full mt-1" /></div>
                                {{-- [akr] --}}
                                <div>
                                    <x-input-label value="Rawat Gabung" />
                                    <x-select-input wire:model="newForm.rawatGabung" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Ya">Ya</option>
                                        <option value="Tidak">Tidak</option>
                                    </x-select-input>
                                </div>
                                {{-- [akr] --}}
                                <div>
                                    <x-input-label value="Konseling ASI" />
                                    <x-select-input wire:model="newForm.asiKonseling" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Ya">Ya</option>
                                        <option value="Tidak">Tidak</option>
                                    </x-select-input>
                                </div>
                                {{-- [akr] Perawatan Metode Kanguru untuk BBLR --}}
                                <div>
                                    <x-input-label value="PMK (Metode Kanguru) — BBLR" />
                                    <x-select-input wire:model="newForm.pmkDilakukan" class="w-full mt-1">
                                        <option value="">—</option>
                                        <option value="Ya">Ya</option>
                                        <option value="Tidak">Tidak</option>
                                        <option value="Tidak Perlu">Tidak Perlu</option>
                                    </x-select-input>
                                </div>
                            </div>
                        </x-border-form>

                        {{-- ══ TTD PETUGAS & KUNCI ══ --}}
                        <x-signature.ttd-petugas :ttd="$newForm['ttd']" :code="$newForm['ttdCode'] ?? ''"
                            :date="$newForm['ttdDate'] ?? ''" :locked="$formReadOnly" sign="ttdSaya" clear="hapusTtd"
                            title="Tanda Tangan Petugas"
                            nameLabel="Petugas (Dokter / Bidan)" dateLabel="Waktu TTD"
                            signLabel="TTD Petugas & Kunci" clearLabel="Batal TTD" />
                        @if (!$formReadOnly)
                            <p class="-mt-2 text-xs text-center text-muted">Menandatangani = mengunci laporan persalinan ini.</p>
                        @endif
                    </fieldset>

                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :lihat="$viewOnly || $isFormLocked" :mengedit="$editingKey">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong>.
            </x-modul-dokumen.footer>

        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/observasi-persalinan-ugd/rm-observasi-persalinan-ugd-actions.blade.php
// Port dari RI (observasi-persalinan-ri) — blade cetak DIPAKAI BERSAMA RI (satu formulir satu kode RM).
// Ubah logika di RI = ubah juga salinan UGD ini.
// Dokumen VK/Kebidanan — Observasi Persalinan (lembar pemantauan per titik-waktu).
// Pola: multi-entri append-only (Draft + Lanjutkan Pengisian + TTD-Kunci + Lihat read-only + tabel expandable),
// disimpan ke datadaftarugd_json. Tiap entri = 1 LEMBAR berisi banyak baris titik-waktu; cetak per-lembar.
// Kunci entri stabil = createdAt. TTD = stempel nama user login (ttdSaya = FINALIZE/kunci), tanpa TTD gambar.
// [akr] = tambahan akreditasi (PP/PAP — Maternal Early Warning Score).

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

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $rjNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-observasi-persalinan-ugd'];

    /** Key penyimpanan di datadaftarugd_json */
    private string $jsonKey = 'observasiPersalinanUGD';

    // SATU entri = SATU lembar observasi berisi BANYAK baris titik-waktu (rows),
    // pola tabel entri ala "Obat Pre Medikasi" di Pra Induksi. Dulu 1 titik-waktu =
    // 1 entri dokumen tersendiri; itu memaksa TTD & kunci berulang padahal cetaknya
    // memang satu lembar berisi semua titik-waktu.
    public array $newForm = [
        'diagnosa' => '',   // diagnosa kerja untuk lembar ini
        'rows'     => [],   // baris titik-waktu (lihat barisKosong())
        'ttd'      => '',   // nama penanda-tangan (myuser_name)
        'ttdDate'  => '',   // tgl/jam TTD (d/m/Y H:i:s)
        'ttdCode'  => '',   // myuser_code penanda-tangan
    ];

    // Field penyusun baris baru (di atas tabel) — dikosongkan lagi tiap kali tersimpan.
    public string $barisJam = '';
    public string $barisSistolik = '';
    public string $barisDiastolik = '';
    public string $barisNadi = '';
    public string $barisRr = '';
    public string $barisSuhu = '';
    public string $barisDjj = '';
    public string $barisHis = '';
    public string $barisEwsScore = '';
    public string $barisObatKeterangan = '';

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

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-observasi-persalinan-ugd']);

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
        $this->dispatch('open-modal', name: 'observasi-persalinan-ugd');
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('observasi-persalinan-ugd-bersih');
        $this->dispatch('close-modal', name: 'observasi-persalinan-ugd');
    }

    /* ===============================
     | SET TANGGAL/JAM SEKARANG
     =============================== */
    public function setNow(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->barisJam = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | BARIS TITIK-WAKTU (tabel entri ala Obat Pre Medikasi)
     =============================== */
    private function barisKosong(): array
    {
        return [
            'jam'            => '',   // titik-waktu observasi (d/m/Y H:i:s)
            'sistolik'       => '',   // mmHg
            'diastolik'      => '',   // mmHg
            'nadi'           => '',   // x/mnt
            'rr'             => '',   // x/mnt
            'suhu'           => '',   // °C
            'djj'            => '',   // x/mnt
            'his'            => '',   // teks, mis. 3x10 menit / 40 detik
            'ewsScore'       => '',   // [akr] Maternal Early Warning Score
            'obatKeterangan' => '',   // drip / infus / obat / keterangan
            // Petugas penambah baris — di-stempel otomatis saat baris disimpan (pola Obat & Cairan RI).
            // Sifat lembar ini evaluatif: tiap titik-waktu bisa diisi petugas/shift berbeda,
            // jadi TTD lembar saja tak cukup untuk menelusuri siapa mencatat apa.
            'petugas'        => '',   // myuser_name saat baris ditambahkan
            'petugasCode'    => '',   // myuser_code saat baris ditambahkan
        ];
    }

    /**
     * Baris entri tahan data lama: sebelum rombakan, satu entri = satu titik-waktu
     * (kolomnya datar tanpa 'rows'). Entri seperti itu dibaca sebagai satu baris.
     */
    private function normalizeRows(array $entry): array
    {
        if (is_array($entry['rows'] ?? null)) {
            return array_values(array_map(
                fn($baris) => $this->pecahTdLegacy(array_replace($this->barisKosong(), is_array($baris) ? $baris : []), is_array($baris) ? $baris : []),
                $entry['rows'],
            ));
        }

        $legacy = $this->pecahTdLegacy(array_replace($this->barisKosong(), array_intersect_key($entry, $this->barisKosong())), $entry);

        return collect($legacy)->contains(fn($nilai) => filled($nilai)) ? [$legacy] : [];
    }

    /** Data lama menyimpan TD gabungan "120/80" — pecah ke sistolik/diastolik. */
    private function pecahTdLegacy(array $baris, array $sumber): array
    {
        if (blank($baris['sistolik']) && blank($baris['diastolik']) && filled($sumber['td'] ?? null)) {
            [$tdSistolik, $tdDiastolik] = array_pad(explode('/', (string) $sumber['td'], 2), 2, '');
            $baris['sistolik'] = trim($tdSistolik);
            $baris['diastolik'] = trim($tdDiastolik);
        }
        return $baris;
    }

    /** Enter di kolom terakhir (x-modul-dokumen.kotak-entri): true = tersimpan, kursor kembali ke kolom pertama. */
    public function tambahBaris(): bool
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return false;
        }

        // validate() didahulukan supaya kolom kosong tetap ditandai merah.
        $this->validateWithToast(
            [
                'barisJam' => ['required', 'string', 'date_format:d/m/Y H:i:s'],
                'barisSistolik' => ['nullable', 'numeric', 'min:0'],
                'barisDiastolik' => ['nullable', 'numeric', 'min:0'],
                'barisNadi' => ['nullable', 'numeric', 'min:0'],
                'barisRr' => ['nullable', 'numeric', 'min:0'],
                'barisSuhu' => ['nullable', 'numeric', 'min:0'],
                'barisDjj' => ['nullable', 'numeric', 'min:0'],
                'barisHis' => ['nullable', 'string', 'max:100'],
                'barisEwsScore' => ['nullable', 'numeric', 'min:0'],
                'barisObatKeterangan' => ['nullable', 'string', 'max:255'],
            ],
            [
                'barisJam.date_format' => ':attribute harus berformat dd/mm/yyyy HH:mm:ss.',
                'barisJam.required' => ':attribute wajib diisi.',
                'barisSistolik.numeric' => ':attribute harus berupa angka.',
                'barisDiastolik.numeric' => ':attribute harus berupa angka.',
                'barisNadi.numeric' => ':attribute harus berupa angka.',
                'barisRr.numeric' => ':attribute harus berupa angka.',
                'barisSuhu.numeric' => ':attribute harus berupa angka.',
                'barisDjj.numeric' => ':attribute harus berupa angka.',
                'barisEwsScore.numeric' => ':attribute harus berupa angka.',
                'barisSistolik.min' => ':attribute tidak boleh kurang dari 0.',
                'barisDiastolik.min' => ':attribute tidak boleh kurang dari 0.',
                'barisNadi.min' => ':attribute tidak boleh kurang dari 0.',
                'barisRr.min' => ':attribute tidak boleh kurang dari 0.',
                'barisSuhu.min' => ':attribute tidak boleh kurang dari 0.',
                'barisDjj.min' => ':attribute tidak boleh kurang dari 0.',
                'barisEwsScore.min' => ':attribute tidak boleh kurang dari 0.',
                'barisHis.max' => ':attribute maksimal :max karakter.',
                'barisObatKeterangan.max' => ':attribute maksimal :max karakter.',
            ],
            [
                'barisJam' => 'Tgl / Jam',
                'barisSistolik' => 'Sistolik',
                'barisDiastolik' => 'Diastolik',
                'barisNadi' => 'Nadi',
                'barisRr' => 'RR',
                'barisSuhu' => 'Suhu',
                'barisDjj' => 'DJJ',
                'barisHis' => 'His',
                'barisEwsScore' => 'EWS Score',
                'barisObatKeterangan' => 'Obat / Drip / Keterangan',
            ],
        );

        // Jam saja belum berarti ada hasil observasi — jangan sampai baris kosong ikut tersimpan.
        if (!$this->adaBarisBelumDitambahkan()) {
            $this->dispatch('toast', type: 'error', message: 'Isi minimal satu hasil observasi.');
            return false;
        }

        $barisBaru = [
            'jam'            => $this->barisJam,
            'sistolik'       => $this->barisSistolik,
            'diastolik'      => $this->barisDiastolik,
            'nadi'           => $this->barisNadi,
            'rr'             => $this->barisRr,
            'suhu'           => $this->barisSuhu,
            'djj'            => $this->barisDjj,
            'his'            => $this->barisHis,
            'ewsScore'       => $this->barisEwsScore,
            'obatKeterangan' => $this->barisObatKeterangan,
            'petugas'        => auth()->user()->myuser_name ?? '',
            'petugasCode'    => auth()->user()->myuser_code ?? '',
        ];

        $tersimpan = $this->simpanPerubahanBaris(
            fn(array $rows) => [...$rows, $barisBaru],
            'Tambah titik-waktu ' . $this->barisJam,
            'Titik-waktu tersimpan.',
        );
        if ($tersimpan) {
            $this->resetBarisInput();
        }

        return $tersimpan;
    }

    public function hapusBaris(int $index): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $barisDihapus = $this->normalizeRows($this->newForm)[$index] ?? null;
        if (!$barisDihapus) {
            return;
        }

        // Dicocokkan lewat ISI baris, bukan nomor urut: petugas lain bisa baru saja menambah baris.
        $this->simpanPerubahanBaris(
            function (array $rows) use ($barisDihapus) {
                $posisi = array_search($barisDihapus, $rows);
                if ($posisi !== false) {
                    unset($rows[$posisi]);
                }
                return array_values($rows);
            },
            'Hapus titik-waktu ' . ($barisDihapus['jam'] ?: '-'),
            'Titik-waktu dihapus.',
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
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan titik-waktu: ' . $e->getMessage());
            return false;
        }

        $this->editingKey = $key;
        $this->dispatch('observasi-persalinan-ugd-bersih');
        $this->dispatch('toast', type: 'success', message: $pesan);

        return true;
    }

    /** Tombol × di baris isian. */
    public function batalBaris(): void
    {
        $this->resetBarisInput();
        $this->resetValidation();
    }

    private function resetBarisInput(): void
    {
        $this->barisJam = '';
        $this->barisSistolik = '';
        $this->barisDiastolik = '';
        $this->barisNadi = '';
        $this->barisRr = '';
        $this->barisSuhu = '';
        $this->barisDjj = '';
        $this->barisHis = '';
        $this->barisEwsScore = '';
        $this->barisObatKeterangan = '';
    }

    /** Baris satu lembar tersimpan, urut kronologis — dipakai tabel entri & detail. */
    public function barisLembar(array $entry): array
    {
        return $this->urutKronologis($this->normalizeRows($entry));
    }

    /** Rentang waktu lembar: "titik pertama – titik terakhir". */
    public function periodeLembar(array $rows): string
    {
        $jam = collect($rows)->pluck('jam')->filter()->values();
        if ($jam->isEmpty()) {
            return '-';
        }
        return $jam->count() === 1 ? $jam->first() : $jam->first() . ' – ' . $jam->last();
    }

    /** Urut kronologis — string dd/mm/yyyy TIDAK boleh di-sort leksikografis. */
    private function urutKronologis(array $rows): array
    {
        return collect($rows)
            ->sortBy(function ($baris) {
                try {
                    return Carbon::createFromFormat('d/m/Y H:i:s', $baris['jam'] ?? '')->timestamp;
                } catch (\Throwable) {
                    return 0;
                }
            })
            ->values()
            ->all();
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
            'diagnosa'  => $this->newForm['diagnosa'] ?? '',
            'rows'      => $this->urutKronologis($this->normalizeRows($this->newForm)),
            'ttd'       => $this->newForm['ttd'] ?? '',
            'ttdCode'   => $this->newForm['ttdCode'] ?? '',
            'ttdDate'   => $this->newForm['ttdDate'] ?? '',
            'createdAt' => $key,
            'finalized' => $finalized,
        ];
    }

    // Cek: lembar punya minimal satu baris titik-waktu.
    private function adaObservasiInti(): bool
    {
        return count($this->normalizeRows($this->newForm)) > 0;
    }

    // Simpan entri (add/update by createdAt) dengan status $finalized. Dipakai draft & kunci.
    // Baris titik-waktu SELALU diambil dari DB (bukan dari layar) lalu diubah lewat $ubahRows, supaya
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
            $rowsTersimpan = $idx === false ? [] : $this->normalizeRows($list[$idx]);
            $entry['rows'] = $this->urutKronologis($ubahRows ? $ubahRows($rowsTersimpan) : $rowsTersimpan);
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
            $this->newForm['rows'] = $entry['rows'];

            $this->appendAdminLogUGD((int) $this->rjNo, $logVerb . ' Observasi Persalinan (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
    }

    /** Baris di kolom entri yang belum ditambahkan ke tabel — hilang kalau modal ditutup sesudah simpan. */
    private function adaBarisBelumDitambahkan(): bool
    {
        return collect([
            $this->barisSistolik,
            $this->barisDiastolik,
            $this->barisNadi,
            $this->barisRr,
            $this->barisSuhu,
            $this->barisDjj,
            $this->barisHis,
            $this->barisEwsScore,
            $this->barisObatKeterangan,
        ])->contains(fn($isian) => filled($isian));
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa wajib TTD)
     =============================== */
    #[On('simpan-observasi-persalinan-ugd')]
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
        if (!$this->adaObservasiInti()) {
            $this->dispatch('toast', type: 'error', message: 'Tambahkan minimal satu baris titik-waktu observasi.');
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
        if (!$this->adaObservasiInti()) {
            $this->dispatch('toast', type: 'error', message: 'Tambahkan minimal satu baris titik-waktu observasi sebelum TTD.');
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
            $this->dispatch('toast', type: 'success', message: 'Observasi ditandatangani & terkunci.');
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
                $this->appendAdminLogUGD((int) $this->rjNo, 'Buka kunci Observasi Persalinan (' . $createdAt . ') oleh ' . $pembukaKunci . ' — TTD petugas dicabut', 'MR');
            });

            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }
            $this->incrementVersion('modal-observasi-persalinan-ugd');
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
        // Entri lama = satu titik-waktu datar (tanpa 'rows') → dibaca jadi satu baris.
        $this->newForm['rows'] = $this->urutKronologis($this->normalizeRows($entry));
        $this->resetBarisInput();
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-observasi-persalinan-ugd');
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
        $this->incrementVersion('modal-observasi-persalinan-ugd');
    }

    private function resetNewForm(): void
    {
        foreach ($this->newForm as $field => $bawaan) {
            $this->newForm[$field] = is_array($bawaan) ? [] : '';
        }
        $this->resetBarisInput();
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

                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Observasi Persalinan — ' . $createdAt, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);

            // Jika entri yang dihapus sedang di form, kosongkan form.
            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-observasi-persalinan-ugd');
            $this->dispatch('toast', type: 'success', message: 'Entri dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK (per-LEMBAR: semua baris = 1 tabel monitoring)
     =============================== */
    public function cetakLembar(string $createdAt)
    {
        $entry = collect($this->entriList)->firstWhere('createdAt', $createdAt);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Lembar observasi tidak ditemukan.');
            return;
        }

        $rows = $this->urutKronologis($this->normalizeRows($entry));

        if (empty($rows)) {
            $this->dispatch('toast', type: 'error', message: 'Belum ada baris observasi untuk dicetak.');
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

            // Diagnosa & TTD kini milik LEMBAR (entri), bukan per baris titik-waktu.
            $diagnosa = $entry['diagnosa'] ?? '';
            $ttd = $entry['ttd'] ?? '';
            $ttdDate = $entry['ttdDate'] ?? '';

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
                'dataRi'      => $this->findDataUGD($this->rjNo) ?: [],
                'rows'        => $rows,
                'diagnosa'    => $diagnosa,
                'ttd'         => $ttd,
                'ttdDate'     => $ttdDate,
                'identitasRs' => $identitasRs,
                'tglCetak'    => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.observasi-persalinan-ri.cetak-observasi-persalinan-ri-print', ['data' => $data])->setPaper('A4');

            return response()->streamDownload(fn() => print $pdf->output(), 'observasi-persalinan-ugd-' . ($pasien['regNo'] ?? $this->rjNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php $opCount = count($entriList ?? []); @endphp
    <x-modul-dokumen.kartu judul="Observasi Persalinan"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$rjNo || $isFormLocked">
        <x-slot:deskripsi>Lembar pemantauan persalinan per titik-waktu — TD, nadi, RR, suhu, DJJ, His, Maternal Early Warning Score (PP/PAP) &amp; catatan obat/drip. Satu entri = satu lembar berisi banyak titik-waktu.</x-slot:deskripsi>
        <x-slot:badge>
            @if ($opCount > 0)
                <x-badge class="shrink-0 whitespace-nowrap" variant="success">{{ $opCount }} titik-waktu</x-badge>
            @else
                <x-badge class="shrink-0 whitespace-nowrap" variant="warning">Belum ada</x-badge>
            @endif
        </x-slot:badge>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Lembar Dibuat', 'Baris', 'Periode Pemantauan', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center']">
                        @forelse (collect($entriList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entry)
                            @php
                                $isFinal = $this->entryIsFinal($entry);
                                $rowKey = $entry['createdAt'] ?? '';
                                $barisLembar = $this->barisLembar($entry);
                                $periodeLembar = $this->periodeLembar($barisLembar);
                            @endphp
                            {{-- Semua baris mulai TERTUTUP: daftar dipakai untuk MEMILIH entri, bukan
                                 membacanya. Baris teratas yang terbuka sendiri bikin grid langsung panjang. --}}
                            <tbody wire:key="observasi-persalinan-ugd-entri-{{ $rowKey ?: $loop->index }}" x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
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
                                        {{ count($barisLembar) }} titik-waktu
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        {{ $periodeLembar }}
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle">
                                        <x-modul-dokumen.status-entri :final="$isFinal" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                        <x-modul-dokumen.aksi-entri jalur="ugd" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                            cetak="cetakLembar"
                                            judulLihat="Lihat detail (read-only)"
                                            judulBukaKunci="Buka Kunci Observasi Persalinan"
                                            pesanBukaKunci="TTD petugas akan dicabut & entri kembali menjadi Draft — proses TTD diulang dari awal. Lanjutkan?"
                                            konfirmasiHapus="Yakin hapus baris observasi ini?" />
                                    </td>
                                </tr>

                                {{-- DETAIL (expand) — semua baris titik-waktu lembar ini --}}
                                <tr x-show="open" x-cloak>
                                    <td colspan="7" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                        <dl class="grid grid-cols-1 gap-x-8 gap-y-3 mb-3 md:grid-cols-2">
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Diagnosa Kerja</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ ($entry['diagnosa'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                                <dd class="mt-0.5">
                                                    <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" :waktu="$entry['ttdDate'] ?? '-'" gaya="biasa" />
                                                </dd>
                                            </div>
                                        </dl>

                                        <div class="overflow-x-auto rounded-2xl">
                                            <table class="ds-table">
                                                <thead>
                                                    <tr>
                                                        <th class="ds-c w-10">No</th>
                                                        <th class="w-48">Tgl / Jam &amp; Petugas</th>
                                                        <th>Tanda Vital</th>
                                                        <th>DJJ / His</th>
                                                        <th>Obat / Drip / Keterangan</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @forelse ($barisLembar as $nomorBaris => $barisDetail)
                                                        <tr>
                                                            <td class="ds-c ds-td-meta">{{ $nomorBaris + 1 }}</td>
                                                            <td>
                                                                <div class="ds-td-strong !text-base">{{ ($barisDetail['jam'] ?? '') ?: '-' }}</div>
                                                                <div class="ds-td-meta !text-sm">{{ ($barisDetail['petugas'] ?? '') ?: '-' }}</div>
                                                            </td>
                                                            <td>
                                                                <x-modul-dokumen.nilai-berlabel :isi="[
                                                                    'TD' => [filled($barisDetail['sistolik'] ?? '') || filled($barisDetail['diastolik'] ?? '') ? (($barisDetail['sistolik'] ?? '') ?: '-') . '/' . (($barisDetail['diastolik'] ?? '') ?: '-') : '', 'mmHg'],
                                                                    'Nadi' => [$barisDetail['nadi'] ?? '', 'x/mnt'],
                                                                    'RR' => [$barisDetail['rr'] ?? '', 'x/mnt'],
                                                                    'Suhu' => [$barisDetail['suhu'] ?? '', '°C'],
                                                                    'EWS' => $barisDetail['ewsScore'] ?? '',
                                                                ]" />
                                                            </td>
                                                            <td><x-modul-dokumen.nilai-berlabel :isi="['DJJ' => [$barisDetail['djj'] ?? '', 'x/mnt'], 'His' => $barisDetail['his'] ?? '']" /></td>
                                                            <td class="!text-base">{{ ($barisDetail['obatKeterangan'] ?? '') ?: '-' }}</td>
                                                        </tr>
                                                    @empty
                                                        <tr>
                                                            <td colspan="5" class="ds-c italic text-muted-soft">Lembar ini belum berisi baris titik-waktu.</td>
                                                        </tr>
                                                    @endforelse
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <x-modul-dokumen.baris-kosong :kolom="7" />
                        @endforelse
        </x-modul-dokumen.tabel-daftar>

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="observasi-persalinan-ugd" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="observasi-persalinan-ugd" wireKey="observasi-persalinan-ugd-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Observasi Persalinan', 'saveEvent' => 'simpan-observasi-persalinan-ugd']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:observasi-persalinan-ugd-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
             wire:key="{{ $this->renderKey('modal-observasi-persalinan-ugd', [$rjNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Observasi Persalinan"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                :jumlah="count($entriList)" :readOnly="$isFormLocked">
                Lembar pemantauan persalinan (VK) — tiap entri = 1 lembar berisi banyak titik-waktu. Diisi Bidan / Perawat.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="observasi-persalinan-display-pasien-{{ $rjNo }}" />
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

                    {{-- ── FORM ENTRI (1 titik-waktu) ── --}}
                    <fieldset @disabled($formReadOnly) class="space-y-4">

                        {{-- Diagnosa (boleh diisi tiap entri) --}}
                        <x-border-form title="Diagnosa Kerja">
                            <div>
                                <x-input-label value="Diagnosa" />
                                <x-textarea wire:model="newForm.diagnosa" rows="2" class="w-full mt-1"
                                    placeholder="mis. G1P0000 hamil aterm inpartu kala I fase aktif" />
                            </div>
                        </x-border-form>

                        {{-- Titik-waktu observasi — input MENYATU dengan tabel (satu baris, kolom sejajar) --}}
                        <x-border-form title="Observasi (Titik-Waktu)">
                            <div class="space-y-3">
                                @if (!$formReadOnly)
                                    <x-modul-dokumen.kotak-entri simpan="tambahBaris" batal="batalBaris" wire:key="observasi-baris-entri"
                                        class="grid-cols-2 sm:grid-cols-4 min-[1360px]:grid-cols-[14.5rem_auto_repeat(6,5.5rem)_minmax(0,1fr)_auto]">
                                        <div class="col-span-2 min-[1360px]:col-span-1">
                                            <x-input-label value="Tgl / Jam" required />
                                            <div class="flex gap-1 mt-1">
                                                <x-text-input wire:model="barisJam" x-on:keydown.enter="if (!$el.value.trim()) $wire.setNow()" placeholder="dd/mm/yyyy HH:mm:ss" :error="$errors->has('barisJam')" class="w-full !px-2" />
                                                <x-now-button wire:click="setNow" x-on:click="fokus(1)" class="!p-2 shrink-0" />
                                            </div>
                                            <x-input-error :messages="$errors->get('barisJam')" class="mt-1" />
                                        </div>
                                        <div>
                                            <x-input-label value="TD (mmHg)" />
                                            <div class="flex items-center gap-1 mt-1">
                                                <x-text-input type="number" wire:model="barisSistolik" :error="$errors->has('barisSistolik')" class="w-full !px-2 min-[1360px]:w-[5.5rem]" placeholder="120" />
                                                <span class="text-muted-soft">/</span>
                                                <x-text-input type="number" wire:model="barisDiastolik" :error="$errors->has('barisDiastolik')" class="w-full !px-2 min-[1360px]:w-[5.5rem]" placeholder="80" />
                                            </div>
                                        </div>
                                        <div>
                                            <x-input-label value="Nadi (x/mnt)" class="whitespace-nowrap" />
                                            <x-text-input type="number" wire:model="barisNadi" :error="$errors->has('barisNadi')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div>
                                            <x-input-label value="RR (x/mnt)" class="whitespace-nowrap" />
                                            <x-text-input type="number" wire:model="barisRr" :error="$errors->has('barisRr')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div>
                                            <x-input-label value="Suhu (°C)" class="whitespace-nowrap" />
                                            <x-text-input type="number" step="0.1" wire:model="barisSuhu" :error="$errors->has('barisSuhu')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div>
                                            <x-input-label value="DJJ (x/mnt)" class="whitespace-nowrap" />
                                            <x-text-input type="number" wire:model="barisDjj" :error="$errors->has('barisDjj')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div>
                                            <x-input-label value="His" />
                                            <x-text-input wire:model="barisHis" :error="$errors->has('barisHis')" class="w-full mt-1 !px-2" placeholder="3x10/40" />
                                        </div>
                                        <div>
                                            <x-input-label value="EWS" />
                                            <x-text-input type="number" wire:model="barisEwsScore" :error="$errors->has('barisEwsScore')" class="w-full mt-1 !px-2" />
                                        </div>
                                        <div class="col-span-2 min-[1360px]:col-span-1">
                                            <x-input-label value="Obat / Drip / Keterangan" />
                                            <x-text-input wire:model="barisObatKeterangan" :error="$errors->has('barisObatKeterangan')" class="w-full mt-1 !px-2" placeholder="mis. RL 20 tpm" />
                                        </div>
                                        <x-slot:petunjuk>
                                            <strong>Enter</strong> = pindah kolom (di Tgl / Jam yang kosong: isi waktu sekarang). <strong>Enter</strong> di kolom Keterangan = langsung tersimpan beserta nama petugasnya.
                                        </x-slot:petunjuk>
                                    </x-modul-dokumen.kotak-entri>
                                @endif

                                <div class="overflow-x-auto bg-canvas border rounded-2xl border-hairline dark:border-gray-700">
                                    <table class="ds-table ds-table-entri min-w-[900px]">
                                        <thead>
                                            <tr>
                                                <th class="ds-c w-10">No</th>
                                                <th class="w-48">Tgl / Jam &amp; Petugas</th>
                                                <th>Tanda Vital</th>
                                                <th>DJJ / His</th>
                                                <th>Obat / Drip / Keterangan</th>
                                                <th class="ds-c w-24">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse ($newForm['rows'] ?? [] as $nomor => $baris)
                                                <tr wire:key="observasi-baris-{{ $nomor }}">
                                                    <td class="ds-c ds-td-meta">{{ $nomor + 1 }}</td>
                                                    <td>
                                                        <div class="ds-td-strong !text-base">{{ ($baris['jam'] ?? '') ?: '-' }}</div>
                                                        <div class="ds-td-meta !text-sm">{{ ($baris['petugas'] ?? '') ?: '-' }}</div>
                                                    </td>
                                                    <td>
                                                        <x-modul-dokumen.nilai-berlabel :isi="[
                                                            'TD' => [filled($baris['sistolik'] ?? '') || filled($baris['diastolik'] ?? '') ? (($baris['sistolik'] ?? '') ?: '-') . '/' . (($baris['diastolik'] ?? '') ?: '-') : '', 'mmHg'],
                                                            'Nadi' => [$baris['nadi'] ?? '', 'x/mnt'],
                                                            'RR' => [$baris['rr'] ?? '', 'x/mnt'],
                                                            'Suhu' => [$baris['suhu'] ?? '', '°C'],
                                                            'EWS' => $baris['ewsScore'] ?? '',
                                                        ]" />
                                                    </td>
                                                    <td><x-modul-dokumen.nilai-berlabel :isi="['DJJ' => [$baris['djj'] ?? '', 'x/mnt'], 'His' => $baris['his'] ?? '']" /></td>
                                                    <td class="!text-base">{{ ($baris['obatKeterangan'] ?? '') ?: '-' }}</td>
                                                    <td class="ds-c">
                                                        @if (!$formReadOnly)
                                                            <x-hapus-button :action="'hapusBaris(' . $nomor . ')'" title="Hapus Baris" :message="'Yakin hapus baris titik-waktu ' . (($baris['jam'] ?? '') ?: 'ini') . '? Baris langsung terhapus dari lembar tersimpan.'" />
                                                        @else
                                                            <span class="text-muted-soft">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="6" class="ds-c italic text-muted-soft">Belum ada baris titik-waktu observasi.</td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </x-border-form>

                        {{-- ══ TTD PETUGAS & KUNCI ══ --}}
                        <x-signature.ttd-petugas :ttd="$newForm['ttd']" :code="$newForm['ttdCode'] ?? ''"
                            :date="$newForm['ttdDate'] ?? ''" :locked="$formReadOnly" sign="ttdSaya" clear="hapusTtd"
                            title="Tanda Tangan Petugas"
                            nameLabel="Petugas (Bidan / Perawat)" dateLabel="Waktu TTD"
                            signLabel="TTD Petugas & Kunci" clearLabel="Batal TTD" />
                        @if (!$formReadOnly)
                            <p class="-mt-2 text-xs text-center text-muted">Menandatangani = mengunci observasi ini.</p>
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

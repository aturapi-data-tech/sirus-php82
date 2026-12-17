<?php
// resources/views/pages/transaksi/ugd/emr-ugd/observasi/rm-observasi-ugd-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\Ews\EwsDefault;
use App\Support\Ews\EwsMaster;
use App\Support\Ews\EwsSkor;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;

    /**
     * IRISAN dokumen: hanya `observasi.observasiLanjutan.tandaVital`.
     *
     * Dokumen `datadaftarugd_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $daftarTandaVital = [];

    /** Penanda dokumen sudah ter-muat (mengganti peran `dataDaftarUGD['regNo']`). */
    public ?string $regNoPasien = null;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-observasi-ugd'];

    /*
     | ── Form entry observasi lanjutan ──
     | Satu entri = TTV + parameter EWS (sama persis dengan Observasi Lanjutan RI).
     | Kunci EWS disimpan datar di entri; hasil skor di sub-array `ews`
     | (keluaran EwsSkor::hitung). Entri lama tanpa `ews` tetap sah — tampil "-".
     */
    public array $observasiLanjutan = [
        'cairan' => '',
        'tetesan' => '',
        'sistolik' => '',
        'distolik' => '',
        'frekuensiNafas' => '',
        'frekuensiNadi' => '',
        'suhu' => '',
        'spo2' => '',
        'gda' => '',
        'gcs' => '',
        'waktuPemeriksaan' => '',
        'pemeriksa' => '',
        // ── EWS ──
        'kesadaran' => '',       // A/C/V/P/U (DEWASA, MEOWS)
        'oksigen' => '',         // ROOM_AIR / O2
        'alatOksigen' => '',     // teks bebas: jenis alat + lpm
        'spo2Skala2' => '',      // SpO₂ skala 2 (gagal nafas tipe 2) — menggantikan spo2 saat diisi
        'keadaanUmum' => '',     // ANAK / NEONATUS
        'kardiovaskular' => '',
        'respirasi' => '',
        'nyeri' => '',           // MEOWS
        'perdarahan' => '',
        'lochea' => '',
        'produksiUrine' => '',
        'proteinUrine' => '',
        'djj' => '',
    ];

    /** Kunci entri yang BUKAN parameter EWS (dirender di baris TTV, bukan baris EWS). */
    private const KUNCI_TTV = ['cairan', 'tetesan', 'sistolik', 'distolik', 'frekuensiNafas', 'frekuensiNadi', 'suhu', 'spo2', 'gda', 'gcs', 'waktuPemeriksaan', 'pemeriksa', 'alatOksigen'];

    public string $ewsVarian = 'DEWASA';
    public ?int $umurHari = null;
    public ?int $umurBulan = null;
    public ?int $umurTahun = null;

    /*
     | ── EWS ──
     | Master dibaca lewat EwsMaster (cache 10 mnt). Bila DDL belum dijalankan,
     | master kosong → baris EWS tidak muncul, TTV tetap bisa disimpan.
     */
    public function ewsMaster(): array
    {
        return EwsMaster::muat();
    }

    public function ewsTersedia(): bool
    {
        return EwsSkor::paramsVarian($this->ewsMaster(), $this->ewsVarian) !== [];
    }

    /** Parameter EWS varian aktif yang perlu field sendiri (belum ada di baris TTV). */
    public function ewsParamTambahan(): array
    {
        $tambahan = [];
        foreach (EwsMaster::paramsDiskor($this->ewsMaster(), $this->ewsVarian) as $kode => $param) {
            if (in_array($kode, self::KUNCI_TTV, true)) {
                continue;
            }
            $tambahan[$kode] = $param + ['pilihan' => EwsMaster::pilihan($this->ewsMaster(), $this->ewsVarian, $kode)];
        }

        return $tambahan;
    }

    public function ewsResponList(): array
    {
        return EwsSkor::responsVarian($this->ewsMaster(), $this->ewsVarian);
    }

    public function ewsAcuanUsia(string $kode): ?array
    {
        return EwsSkor::acuanUsia($this->ewsMaster(), $this->ewsVarian, $kode, $this->umurBulan);
    }

    /** Varian yang disarankan dari umur pasien (null bila umur tak diketahui). */
    public function ewsVarianDisarankan(): ?string
    {
        return EwsSkor::varianUntukUmur($this->umurHari, $this->umurTahun);
    }

    public function ewsVarianList(): array
    {
        return EwsMaster::varianTersedia($this->ewsMaster()) ?: EwsDefault::VARIAN;
    }

    private function tentukanUmurDanVarian(?string $regNo): void
    {
        $birthDate = empty($regNo) ? null : DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('birth_date');
        $umur = EwsSkor::umurDari($birthDate);
        $this->umurHari  = $umur['hari'];
        $this->umurBulan = $umur['bulan'];
        $this->umurTahun = $umur['tahun'];

        // Varian mengikuti umur; entri terakhir yang sudah memilih varian (mis. MEOWS) lebih diutamakan.
        $terakhir = collect($this->daftarTandaVital)
            ->sortByDesc(fn($item) => strtotime(str_replace('/', '-', $item['waktuPemeriksaan'] ?? '')) ?: 0)
            ->first();
        $varianTerakhir = $terakhir['ewsVarian'] ?? null;

        $this->ewsVarian = array_key_exists((string) $varianTerakhir, EwsDefault::VARIAN)
            ? $varianTerakhir
            : (EwsSkor::varianUntukUmur($this->umurHari, $this->umurTahun) ?? 'DEWASA');
    }

    /** Ganti varian → kosongkan isian EWS varian sebelumnya supaya tidak ikut tersimpan. */
    public function updatedEwsVarian(string $varian): void
    {
        if (!array_key_exists($varian, EwsDefault::VARIAN)) {
            $this->ewsVarian = 'DEWASA';
        }
        foreach (array_keys($this->observasiLanjutan) as $kode) {
            if (!in_array($kode, self::KUNCI_TTV, true)) {
                $this->observasiLanjutan[$kode] = '';
            }
        }
        $this->resetValidation();
        $this->hitungPratinjauEws();
    }

    /** Pratinjau skor dari isian form (dihitung ulang tiap field selesai diisi), sebelum disimpan. */
    public ?array $ewsPratinjau = null;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarTandaVital = $data['observasi']['observasiLanjutan']['tandaVital'] ?? [];
        $this->regNoPasien = $data['regNo'] ?? null;
    }

    public function hitungPratinjauEws(): void
    {
        if (!$this->ewsTersedia()) {
            $this->ewsPratinjau = null;
            return;
        }
        $adaIsi = collect($this->observasiLanjutan)->except(['waktuPemeriksaan', 'pemeriksa', 'cairan', 'tetesan'])->filter(fn($v) => $v !== '' && $v !== null)->isNotEmpty();
        $this->ewsPratinjau = $adaIsi
            ? EwsSkor::hitung($this->ewsVarian, $this->observasiLanjutan, $this->ewsMaster(), $this->umurBulan)
            : null;
    }

    public function updatedObservasiLanjutan(): void
    {
        $this->hitungPratinjauEws();
    }

    /** Aturan validasi parameter EWS wajib untuk varian aktif — dari master, bukan hard-code. */
    private function aturanEws(): array
    {
        $rules = [];
        $attributes = [];
        foreach ($this->ewsParamTambahan() as $kode => $param) {
            if (($param['wajib'] ?? '1') !== '1') {
                continue;
            }
            $rules["observasiLanjutan.{$kode}"] = $param['tipe'] === 'PILIHAN' ? 'required' : 'required|numeric';
            $attributes["observasiLanjutan.{$kode}"] = $param['param_desc'];
        }

        return [$rules, $attributes];
    }

    /* ===============================
     | MOUNT
     =============================== */
    /**
     * rjNo datang lewat PROP dari induk EMR UGD (seksi lahir di dalam @if($rjNo)),
     * bukan lagi lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk pemanggil dari luar modal.
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-observasi-ugd']);

        if (filled($rjNo)) {
            $this->openObservasi($rjNo);
        }
    }

    /*
     | ── DUA LAYAR DALAM MODAL (pola modul dokumen) ──
     | Kartu di tab EMR = riwayat baca saja; isi & hapus ada di modal penuh.
     | Simpan = formulir dikosongkan dan modal ditutup.
     */
    public string $layar = 'daftar';
    /** Isi modal baru dirender sesudah dibuka, supaya membuka EMR tetap ringan. */
    public bool $modalTerbuka = false;

    public function diForm(): bool
    {
        return !$this->isFormLocked && $this->layar === 'form';
    }

    public function namaModal(): string
    {
        return 'observasi-lanjutan-ugd-' . ($this->rjNo ?? 'init');
    }

    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        // Dibaca ulang dari DB: petugas lain bisa saja sudah menambah observasi sejak EMR dibuka.
        $this->openObservasi($this->rjNo);
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: $this->namaModal());
    }

    /** Dipanggil peringatan "belum disimpan" & tombol Tutup; isian yang tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->kembaliKeDaftar();
        $this->dispatch('close-modal', name: $this->namaModal());
    }

    public function tambahEntri(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->kosongkanFormulir();
        $this->layar = 'form';
    }

    public function kembaliKeDaftar(): void
    {
        $this->kosongkanFormulir();
        $this->layar = 'daftar';
    }

    private function kosongkanFormulir(): void
    {
        $this->reset(['observasiLanjutan', 'ewsPratinjau']);
        $this->resetValidation();
        $this->setWaktuPemeriksaan();
        $this->incrementVersion('modal-observasi-ugd');
        $this->dispatch('observasi-lanjutan-ugd-bersih');
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-observasi-ugd')]
    public function openObservasi(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        // Diisi SEBELUM tentukanUmurDanVarian() — fungsi itu membaca entri terakhir dari sini.
        $this->muatDariDokumen($data);

        // Generate ID untuk data lama yang belum ada ID
        $this->generateIds('observasi_');

        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);
        $this->tentukanUmurDanVarian($this->regNoPasien);

        // Set waktu default
        $this->setWaktuPemeriksaan();

        $this->incrementVersion('modal-observasi-ugd');
    }

    /* ===============================
     | RELOAD SETELAH SIMPAN EMR GLOBAL
     | Simpan SOAP mem-morph parent EMR → komponen pasif (tak dapat event save) ikut
     | ter-wipe ("Data UGD belum dimuat"). Muat ulang HANYA bila memang ter-wipe
     | (regNoPasien hilang), supaya input berjalan tak ke-reset.
     =============================== */
    #[On('refresh-after-ugd.saved')]
    public function reloadAfterUgdSaved(): void
    {
        if (empty($this->rjNo) || !empty($this->regNoPasien)) {
            return;
        }

        $this->openObservasi((int) $this->rjNo);
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        [$aturanEws] = $this->aturanEws();

        return [
            'observasiLanjutan.sistolik' => 'required|numeric',
            'observasiLanjutan.distolik' => 'required|numeric',
            'observasiLanjutan.frekuensiNafas' => 'required|numeric',
            'observasiLanjutan.frekuensiNadi' => 'required|numeric',
            'observasiLanjutan.suhu' => 'required|numeric',
            'observasiLanjutan.spo2' => 'required|numeric',
            'observasiLanjutan.spo2Skala2' => 'nullable|numeric',
            'observasiLanjutan.waktuPemeriksaan' => 'required|date_format:d/m/Y H:i:s',
            'observasiLanjutan.pemeriksa' => 'required',
            ...$aturanEws,
        ];
    }

    protected function messages(): array
    {
        return [
            'observasiLanjutan.sistolik.required' => ':attribute wajib diisi.',
            'observasiLanjutan.sistolik.numeric' => ':attribute harus berupa angka.',
            'observasiLanjutan.distolik.required' => ':attribute wajib diisi.',
            'observasiLanjutan.distolik.numeric' => ':attribute harus berupa angka.',
            'observasiLanjutan.frekuensiNafas.required' => ':attribute wajib diisi.',
            'observasiLanjutan.frekuensiNafas.numeric' => ':attribute harus berupa angka.',
            'observasiLanjutan.frekuensiNadi.required' => ':attribute wajib diisi.',
            'observasiLanjutan.frekuensiNadi.numeric' => ':attribute harus berupa angka.',
            'observasiLanjutan.suhu.required' => ':attribute wajib diisi.',
            'observasiLanjutan.suhu.numeric' => ':attribute harus berupa angka.',
            'observasiLanjutan.spo2.required' => ':attribute wajib diisi.',
            'observasiLanjutan.spo2.numeric' => ':attribute harus berupa angka.',
            'observasiLanjutan.waktuPemeriksaan.required' => ':attribute wajib diisi.',
            'observasiLanjutan.waktuPemeriksaan.date_format' => ':attribute harus format dd/mm/yyyy HH:ii:ss.',
            'observasiLanjutan.pemeriksa.required' => ':attribute wajib diisi.',
            'observasiLanjutan.spo2Skala2.numeric' => ':attribute harus berupa angka.',

            // Isian EWS tambahan berasal dari master (kodenya tidak tetap), jadi pesannya per aturan.
            'required' => ':attribute wajib diisi.',
            'numeric' => ':attribute harus berupa angka.',
        ];
    }

    protected function validationAttributes(): array
    {
        [, $atributEws] = $this->aturanEws();

        return [
            'observasiLanjutan.sistolik' => 'TD Sistolik',
            'observasiLanjutan.distolik' => 'TD Diastolik',
            'observasiLanjutan.frekuensiNafas' => 'Frekuensi Nafas',
            'observasiLanjutan.frekuensiNadi' => 'Frekuensi Nadi',
            'observasiLanjutan.suhu' => 'Suhu',
            'observasiLanjutan.spo2' => 'SpO₂',
            'observasiLanjutan.spo2Skala2' => 'SpO₂ skala 2',
            'observasiLanjutan.waktuPemeriksaan' => 'Waktu Pemeriksaan',
            'observasiLanjutan.pemeriksa' => 'Pemeriksa',
            ...$atributEws,
        ];
    }

    /* ===============================
     | ADD OBSERVASI LANJUTAN
     =============================== */
    #[On('save-rm-observasi-ugd')]
    public function addObservasiLanjutan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        $this->observasiLanjutan['pemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->validate();

        // Skor EWS dihitung SEKALI di sini dan disimpan bersama entri.
        $hasilEws = $this->ewsTersedia()
            ? EwsSkor::hitung($this->ewsVarian, $this->observasiLanjutan, $this->ewsMaster(), $this->umurBulan)
            : null;
        if ($hasilEws !== null && $hasilEws['frekuensiMenit'] !== null) {
            $hasilEws['pantauUlang'] = Carbon::createFromFormat('d/m/Y H:i:s', $this->observasiLanjutan['waktuPemeriksaan'])
                ->addMinutes($hasilEws['frekuensiMenit'])->format('d/m/Y H:i');
        }

        try {
            DB::transaction(function () use ($hasilEws) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // 3. Inisialisasi struktur jika belum ada
                $data['observasi']['observasiLanjutan'] ??= [
                    'tandaVitalTab' => 'Observasi Lanjutan',
                    'tandaVital' => [],
                ];
                $data['observasi']['observasiLanjutan']['tandaVital'] ??= [];

                // 4. Cek duplikasi waktu
                $exists = collect($data['observasi']['observasiLanjutan']['tandaVital'])->firstWhere('waktuPemeriksaan', $this->observasiLanjutan['waktuPemeriksaan']);

                if ($exists) {
                    throw new \RuntimeException('Data pada waktu tersebut sudah ada.');
                }

                // 5. Tambah entry baru
                $data['observasi']['observasiLanjutan']['tandaVital'][] = array_merge(
                    ['id' => uniqid('observasi_')],
                    $this->observasiLanjutan,
                    ['ewsVarian' => $this->ewsVarian, 'ews' => $hasilEws],
                );
                $data['observasi']['observasiLanjutan']['tandaVital'] = array_values($data['observasi']['observasiLanjutan']['tandaVital']);

                // 6. Log
                $ringkasEws = $hasilEws === null ? '' : ' - EWS ' . $hasilEws['total'] . ' (' . ($hasilEws['kategori'] ?? '-') . ')';
                $data['observasi']['observasiLanjutan']['tandaVitalLog'] = [
                    'userLogDesc' => 'Tambah Observasi Lanjutan UGD (' . $this->observasiLanjutan['waktuPemeriksaan'] . ')' . $ringkasEws,
                    'userLog' => auth()->user()->myuser_name ?? '',
                    'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                    'userLogCat' => 'MR',
                ];

                // 7. Simpan JSON
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
                $this->generateIds('observasi_');
            });

            // 8. Reset form + notify — di luar transaksi
            $this->closeModal();   // riwayat terbaru langsung terlihat di kartu tab EMR
            // Segarkan display pasien (badge EWS terakhir) — komponen ini sendiri kebal karena regNo sudah terisi.
            $this->dispatch('refresh-after-ugd.saved');
            $pesan = 'Observasi Lanjutan berhasil ditambahkan.';
            if ($hasilEws !== null) {
                $pesan .= ' Skor EWS ' . $hasilEws['total'] . ' — ' . ($hasilEws['kategori'] ?? '-') . ', ' . strtolower((string) ($hasilEws['frekuensi'] ?? 'pantau sesuai kebijakan')) . '.';
            }
            $this->dispatch('toast', type: ($hasilEws['adaMerah'] ?? false) || (($hasilEws['total'] ?? 0) >= 5) ? 'warning' : 'success', message: $pesan);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE OBSERVASI LANJUTAN
     =============================== */
    public function removeObservasiLanjutan(string $waktuPemeriksaan): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($waktuPemeriksaan) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan.');
                }

                if (!isset($data['observasi']['observasiLanjutan']['tandaVital'])) {
                    throw new \RuntimeException('Data observasi tidak ditemukan.');
                }

                // 3. Hapus berdasarkan waktu
                $data['observasi']['observasiLanjutan']['tandaVital'] = collect($data['observasi']['observasiLanjutan']['tandaVital'])
                    ->reject(fn($row) => (string) ($row['waktuPemeriksaan'] ?? '') === (string) $waktuPemeriksaan)
                    ->values()
                    ->all();

                // 4. Update log
                $data['observasi']['observasiLanjutan']['tandaVitalLog'] = [
                    'userLogDesc' => 'Hapus Observasi Lanjutan UGD (' . $waktuPemeriksaan . ')',
                    'userLog' => auth()->user()->myuser_name ?? '',
                    'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
                    'userLogCat' => 'MR',
                ];

                // 5. Simpan JSON
                $this->updateJsonUGD($this->rjNo, $data);
                $this->muatDariDokumen($data);
                $this->generateIds('observasi_');
            });

            // 6. Notify — di luar transaksi
            $this->incrementVersion('modal-observasi-ugd');
            $this->dispatch('refresh-after-ugd.saved');
            $this->dispatch('toast', type: 'success', message: 'Observasi Lanjutan berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | SET WAKTU
     =============================== */
    public function setWaktuPemeriksaan(): void
    {
        $this->observasiLanjutan['waktuPemeriksaan'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function generateIds(string $prefix): void
    {
        foreach ($this->daftarTandaVital as &$item) {
            $item['id'] ??= uniqid($prefix);
        }
        unset($item);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->layar = 'daftar';
        $this->isFormLocked = false;
        $this->daftarTandaVital = [];
        $this->regNoPasien = null;
        $this->reset(['observasiLanjutan', 'ewsPratinjau']);
    }
};
?>

{{-- Pola dua layar seperti modul dokumen: kartu riwayat di tab → modal penuh (daftar ⇄ formulir).
     Isian di modal ditahan di sini supaya tidak menandai tab EMR "belum disimpan": simpannya di modal. --}}
<div x-on:input.stop x-on:change.stop>
    <x-modul-dokumen.kartu judul="Observasi Lanjutan" :jumlah="count($daftarTandaVital)" satuan="observasi"
        tombol="Buka Observasi" :nonaktif="blank($regNoPasien)">
        <x-slot:deskripsi>Tanda vital berkala dan skor EWS selama pasien di UGD.</x-slot:deskripsi>
        <x-observasi-lanjutan.tabel :daftar="$daftarTandaVital" kartu />
    </x-modul-dokumen.kartu>

    <x-modal :name="$this->namaModal()" size="full" height="full" focusable>
        @if ($modalTerbuka)
            <x-tabbed-dirty-modal-content :name="$this->namaModal()" :wireKey="$this->namaModal() . '-isi'" wrapperClass="flex flex-col min-h-full"
                :tabs="[['key' => 'formulir', 'label' => 'Observasi Lanjutan', 'saveEvent' => 'save-rm-observasi-ugd']]">

                {{-- Server memberi tahu formulir sudah tersimpan / dikosongkan → penanda "belum disimpan" dicabut --}}
                <div class="hidden" x-on:observasi-lanjutan-ugd-bersih.window="markClean('formulir')"></div>

                <x-modul-dokumen.header judul="Observasi Lanjutan"
                    ikon="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z"
                    jalur="UGD" :jumlah="count($daftarTandaVital)" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                    {{ $this->diForm() ? 'Isi satu pemeriksaan, lalu Simpan.' : 'Klik baris untuk melihat rincian skor EWS.' }}
                </x-modul-dokumen.header>

                <div class="px-4 pt-2">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo" wire:key="observasi-lanjutan-display-pasien-{{ $rjNo }}" />
                </div>

                @if ($this->diForm())
                    <div class="flex-1 p-4" wire:key="{{ $this->renderKey('modal-observasi-ugd', [$rjNo ?? 'new']) }}"
                        x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
                {{-- FORM INPUT --}}
                @if (!$isFormLocked)
                    {{-- Tiap kelompok isian dibingkai x-border-form berjudul --}}
                    <div class="space-y-3">

                        {{-- BARIS EWS: parameter tambahan varian aktif (dari master, bukan hard-code) — skor dihitung
                             otomatis saat Tambah. Enter di dalam baris ini pindah ke field berikutnya; di field terakhir turun ke baris TTV.
                             Tidak tampil bila master EWS belum ada di environment (DDL belum jalan) — TTV tetap bisa disimpan. --}}
                        @if ($this->ewsTersedia())
                            @php
                                $ewsParamTambahan = $this->ewsParamTambahan();
                                $acuanNadi = $this->ewsAcuanUsia('nadiNormal');
                                $acuanNafas = $this->ewsAcuanUsia('nafasNormal');
                                // Lebar kolom: pilihan berlabel panjang (> 2 opsi) memakai 2 kolom; "Alat O₂" ikut setelah oksigen.
                                $ewsLebar = [];
                                foreach ($ewsParamTambahan as $kodeLebar => $paramLebar) {
                                    $ewsLebar[$kodeLebar] = $paramLebar['tipe'] === 'PILIHAN' && count($paramLebar['pilihan']) > 2 ? 2 : 1;
                                    if ($kodeLebar === 'oksigen') {
                                        $ewsLebar['alatOksigen'] = 1;
                                    }
                                }
                                $ewsTotalLebar = max(1, array_sum($ewsLebar));
                                // Pilih jumlah kolom (4-6) yang membagi habis total lebar supaya barisnya penuh; kalau tidak ada, 6.
                                $ewsKolom = collect([6, 5, 4])->first(fn($n) => $ewsTotalLebar % $n === 0) ?? 6;
                                if ($ewsTotalLebar < 4) {
                                    $ewsKolom = $ewsTotalLebar;
                                }
                                $ewsGridKelas = match ($ewsKolom) {
                                    1 => 'grid-cols-1',
                                    2 => 'grid-cols-2',
                                    3 => 'grid-cols-2 md:grid-cols-3',
                                    4 => 'grid-cols-2 md:grid-cols-4',
                                    5 => 'grid-cols-2 md:grid-cols-5',
                                    default => 'grid-cols-2 md:grid-cols-4 xl:grid-cols-6',
                                };
                                @endphp
                            <x-border-form title="Skor EWS" padding="p-3" titleClass="!mb-2">
                            <div
                                x-on:keydown.enter.prevent="
                                    const sel = 'input:not([type=hidden]), select';
                                    if (!$event.target.matches(sel)) return;
                                    const els = [...$el.querySelectorAll(sel)].filter(x => !x.disabled && x.offsetParent !== null);
                                    const i = els.indexOf($event.target);
                                    if (i > -1 && i < els.length - 1) { els[i + 1].focus() } else { $refs.olWaktu?.focus() }">
                                <div class="flex flex-wrap items-center gap-2 mb-2">
                                    <x-select-input wire:model.live="ewsVarian" class="!w-auto" aria-label="Varian EWS">
                                        @foreach ($this->ewsVarianList() as $kode => $label)
                                            <option value="{{ $kode }}">{{ EwsDefault::labelVarianLengkap($kode) }}</option>
                                        @endforeach
                                    </x-select-input>
                                    @php
                                        $ewsDisarankan = $this->ewsVarianDisarankan();
                                        $ewsVarianLabel = $this->ewsVarianList();
                                    @endphp
                                    @if ($umurTahun !== null)
                                        <x-badge variant="gray">Umur {{ $umurTahun >= 1 ? $umurTahun . ' th' : ($umurBulan >= 1 ? $umurBulan . ' bln' : $umurHari . ' hr') }}</x-badge>
                                        @if ($ewsDisarankan)
                                            <span class="text-xs text-muted dark:text-gray-400">sesuai umur: <b>{{ $ewsVarianLabel[$ewsDisarankan] ?? $ewsDisarankan }}</b></span>
                                        @endif
                                        @if ($ewsDisarankan && $ewsDisarankan !== $ewsVarian)
                                            <x-badge variant="warning">dipilih manual: {{ $ewsVarianLabel[$ewsVarian] ?? $ewsVarian }}</x-badge>
                                        @endif
                                    @else
                                        <x-badge variant="warning">tgl lahir kosong, varian dipilih manual</x-badge>
                                    @endif
                                    @if ($acuanNadi)
                                        <x-badge variant="info">Nadi normal {{ EwsDefault::labelRentang($acuanNadi['batas_bawah'], $acuanNadi['batas_atas']) }} x/mnt</x-badge>
                                    @endif
                                    @if ($acuanNafas)
                                        <x-badge variant="info">Nafas normal {{ EwsDefault::labelRentang($acuanNafas['batas_bawah'], $acuanNafas['batas_atas']) }} x/mnt</x-badge>
                                    @endif
                                    <span class="text-xs text-muted-soft">Skor, frekuensi pantau & respon dihitung otomatis saat Simpan.</span>
                                </div>
                                <div class="grid gap-x-2 gap-y-1 {{ $ewsGridKelas }}">
                                    @foreach ($ewsParamTambahan as $kode => $param)
                                        <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0 {{ ($ewsLebar[$kode] ?? 1) === 2 ? 'col-span-2' : '' }}"
                                            wire:key="ews-field-{{ $ewsVarian }}-{{ $kode }}">
                                            <x-input-label class="mb-1">{{ $param['param_desc'] }}{{ ($param['wajib'] ?? '1') === '1' ? ' *' : '' }}</x-input-label>
                                            @if ($param['tipe'] === 'PILIHAN')
                                                <x-select-input wire:model.live="observasiLanjutan.{{ $kode }}" class="w-full mt-auto"
                                                    :error="$errors->has('observasiLanjutan.' . $kode)" :id="$loop->first ? 'ews-ugd-first' : null">
                                                    <option value="">— pilih —</option>
                                                    @foreach ($param['pilihan'] as $pilihanKode => $pilihanLabel)
                                                        <option value="{{ $pilihanKode }}">{{ $pilihanLabel }}</option>
                                                    @endforeach
                                                </x-select-input>
                                            @else
                                                <x-text-input wire:model.blur="observasiLanjutan.{{ $kode }}" type="number" step="0.1"
                                                    placeholder="{{ $param['satuan'] ?? '' }}" class="w-full mt-auto"
                                                    :error="$errors->has('observasiLanjutan.' . $kode)" :id="$loop->first ? 'ews-ugd-first' : null" />
                                            @endif
                                            <x-input-error :messages="$errors->get('observasiLanjutan.' . $kode)" class="mt-1 mb-2" />
                                        </div>
                                        @if ($kode === 'oksigen')
                                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0" wire:key="ews-field-{{ $ewsVarian }}-alatOksigen">
                                                <x-input-label class="mb-1">Alat O₂ / lpm</x-input-label>
                                                <x-text-input wire:model="observasiLanjutan.alatOksigen" placeholder="NRBM 10 lpm" class="w-full mt-auto" />
                                            </div>
                                        @endif
                                    @endforeach
                                </div>
                                @if ($ewsPratinjau)
                                    <div class="flex flex-wrap items-center gap-1.5 mt-3 text-xs">
                                        <span class="font-semibold text-body dark:text-gray-300">Pratinjau skor:</span>
                                        @foreach ($ewsPratinjau['per'] as $kode => $skorParam)
                                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded {{ EwsSkor::skorKelas($skorParam['skor']) }}"
                                                title="{{ $skorParam['label'] ?? 'belum diisi' }}" wire:key="pratinjau-{{ $kode }}">{{ $skorParam['desc'] }} <b>{{ $skorParam['skor'] ?? '?' }}</b></span>
                                        @endforeach
                                        <span class="inline-flex items-center px-2 py-0.5 rounded font-bold {{ EwsSkor::warnaKelas($ewsPratinjau['warna'] ?? null) }}">Total {{ $ewsPratinjau['total'] }}</span>
                                        @if ($ewsPratinjau['kategori'])
                                            <span class="text-muted dark:text-gray-400">{{ $ewsPratinjau['kategori'] }} · {{ $ewsPratinjau['frekuensi'] }}</span>
                                        @endif
                                        @if (!$ewsPratinjau['lengkap'])
                                            <span class="text-warning-deep">belum lengkap: {{ implode(', ', $ewsPratinjau['kurang']) }}</span>
                                        @endif
                                    </div>
                                @endif
                            </div>
                            </x-border-form>
                        @endif

                        {{-- SATU BARIS (disamakan dengan Observasi Lanjutan RI): Waktu Pemeriksaan, Cairan, Tetesan, lalu semua nilai numerik.
                             15 kolom di layar lebar (waktu 3 + cairan 2 + tetesan 2 + 8 field @1) — di layar sempit membungkus.
                             Tiap sel = 3 baris subgrid (label, input, pesan error): label 2 baris atau error aktif tidak menggeser kotak input.
                             Enter-chain (pola e-resep): waktu → cairan → tetesan → sistolik → ... → gcs → simpan (tanpa tombol Tambah). --}}
                        <x-border-form title="Waktu, Cairan & Tanda Vital" padding="p-3" titleClass="!mb-2">
                        <div class="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-[repeat(15,minmax(0,1fr))] gap-x-2 gap-y-1">
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0 col-span-2 xl:col-span-3">
                                <x-input-label value="Waktu Pemeriksaan *" class="mb-1" />
                                <div class="flex items-center gap-1 mt-auto">
                                    <x-text-input wire:model="observasiLanjutan.waktuPemeriksaan" :error="$errors->has('observasiLanjutan.waktuPemeriksaan')"
                                        placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="olWaktu"
                                        x-init="$nextTick(() => (document.getElementById('ews-ugd-first') ?? $el).focus())"
                                        x-on:keydown.enter.prevent="$refs.olCairan.focus()" />
                                    <x-now-button wire:click.prevent="setWaktuPemeriksaan" />
                                </div>
                                <x-input-error :messages="$errors->get('observasiLanjutan.waktuPemeriksaan')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0 col-span-2 xl:col-span-2">
                                <x-input-label value="Cairan" class="mb-1" />
                                <x-text-input wire:model="observasiLanjutan.cairan" placeholder="Jenis cairan"
                                    class="w-full mt-auto" x-ref="olCairan"
                                    x-on:keydown.enter.prevent="$refs.olTetesan.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.cairan')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0 xl:col-span-2">
                                <x-input-label class="mb-1">Tetesan<br>(tetes/menit)</x-input-label>
                                <x-text-input wire:model="observasiLanjutan.tetesan" placeholder="Tetesan/menit"
                                    class="w-full mt-auto" x-ref="olTetesan"
                                    x-on:keydown.enter.prevent="$refs.olSistolik.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.tetesan')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">Sistolik<br>(mmHg)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.sistolik" type="number"
                                    class="w-full mt-auto" x-ref="olSistolik"
                                    :error="$errors->has('observasiLanjutan.sistolik')"
                                    x-on:keydown.enter.prevent="$refs.olDistolik.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.sistolik')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">Diastolik<br>(mmHg)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.distolik" type="number"
                                    class="w-full mt-auto" x-ref="olDistolik"
                                    :error="$errors->has('observasiLanjutan.distolik')"
                                    x-on:keydown.enter.prevent="$refs.olNadi.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.distolik')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">Nadi<br>(x/mnt)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.frekuensiNadi" type="number"
                                    class="w-full mt-auto" x-ref="olNadi"
                                    :error="$errors->has('observasiLanjutan.frekuensiNadi')"
                                    x-on:keydown.enter.prevent="$refs.olNafas.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.frekuensiNadi')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">Nafas<br>(x/mnt)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.frekuensiNafas" type="number"
                                    class="w-full mt-auto" x-ref="olNafas"
                                    :error="$errors->has('observasiLanjutan.frekuensiNafas')"
                                    x-on:keydown.enter.prevent="$refs.olSuhu.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.frekuensiNafas')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">Suhu<br>(°C)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.suhu" type="number"
                                    step="0.1"
                                    class="w-full mt-auto" x-ref="olSuhu"
                                    :error="$errors->has('observasiLanjutan.suhu')"
                                    x-on:keydown.enter.prevent="$refs.olSpo2.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.suhu')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">SpO₂<br>(%)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.spo2" type="number"
                                    class="w-full mt-auto" x-ref="olSpo2"
                                    :error="$errors->has('observasiLanjutan.spo2')"
                                    x-on:keydown.enter.prevent="$refs.olGda.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.spo2')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">GDA<br>(mg/dL)</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.gda" type="number"
                                    step="0.1"
                                    class="w-full mt-auto" x-ref="olGda"
                                    :error="$errors->has('observasiLanjutan.gda')"
                                    x-on:keydown.enter.prevent="$refs.olGcs.focus()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.gda')" class="mt-1 mb-2" />
                            </div>
                            <div class="grid grid-cols-1 grid-rows-subgrid row-span-3 gap-y-0">
                                <x-input-label class="mb-1">GCS<br>&nbsp;</x-input-label>
                                <x-text-input wire:model.blur="observasiLanjutan.gcs" type="number"
                                    class="w-full mt-auto" x-ref="olGcs"
                                    :error="$errors->has('observasiLanjutan.gcs')"
                                    x-on:keydown.enter.prevent="$el.blur(); $wire.addObservasiLanjutan()" />
                                <x-input-error :messages="$errors->get('observasiLanjutan.gcs')" class="mt-1 mb-2" />
                            </div>
                        </div>
                        </x-border-form>

                    </div>
                @endif
                    </div>
                @else
                    <div class="flex-1 p-4 space-y-4" wire:key="observasi-lanjutan-daftar-{{ $rjNo }}">
                        <x-observasi-lanjutan.tabel :daftar="$daftarTandaVital" :hapus="$isFormLocked ? null : 'removeObservasiLanjutan'" />

                {{-- KETERANGAN SKOR EWS — tabel respon varian aktif (dari master), tertutup secara bawaan --}}
                @if ($this->ewsTersedia())
                    <div x-data="{ terbuka: false }"
                        class="text-xs border rounded-xl border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-200">
                        <button type="button" x-on:click="terbuka = !terbuka" class="flex items-center justify-between w-full px-3 py-2 font-semibold text-left">
                            <span>Keterangan skor {{ $this->ewsVarianList()[$ewsVarian] ?? $ewsVarian }}: risiko, frekuensi pantau & respon klinis</span>
                            <span x-text="terbuka ? 'Tutup' : 'Selengkapnya'" class="font-normal underline"></span>
                        </button>
                        <div x-show="terbuka" x-cloak class="px-3 pb-3">
                            <table class="w-full">
                                <thead>
                                    <tr class="text-left">
                                        <th class="py-1 pr-2">Total skor</th>
                                        <th class="py-1 pr-2">Risiko</th>
                                        <th class="py-1 pr-2">Pantau ulang</th>
                                        <th class="py-1">Respon klinis</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($this->ewsResponList() as $respon)
                                        <tr wire:key="ews-ket-{{ $ewsVarian }}-{{ $respon['urutan'] }}" class="align-top border-t border-blue-200/60 dark:border-blue-900/60">
                                            <td class="py-1 pr-2 whitespace-nowrap">
                                                <span class="inline-block px-1.5 rounded font-semibold {{ EwsSkor::warnaKelas($respon['warna']) }}">{{ EwsSkor::labelRespon($respon) }}</span>
                                            </td>
                                            <td class="py-1 pr-2 whitespace-nowrap">{{ $respon['kategori'] }}</td>
                                            <td class="py-1 pr-2 whitespace-nowrap">{{ $respon['frekuensi'] }}</td>
                                            <td class="py-1">{{ $respon['respon'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- GRAFIK --}}
                @if (!empty($daftarTandaVital))
                    @php
                        $sortedForChart = collect($daftarTandaVital)
                            ->sortBy(
                                fn($item) => Carbon::createFromFormat(
                                    'd/m/Y H:i:s',
                                    $item['waktuPemeriksaan'] ?? '01/01/2000 00:00:00',
                                )->timestamp,
                            )
                            ->values();
                        $chartLabels = $sortedForChart->pluck('waktuPemeriksaan')->toArray();
                        $chartSuhu = $sortedForChart
                            ->map(fn($i) => is_numeric($i['suhu'] ?? null) ? (float) $i['suhu'] : null)
                            ->toArray();
                        $chartNadi = $sortedForChart
                            ->map(fn($i) => is_numeric($i['frekuensiNadi'] ?? null) ? (int) $i['frekuensiNadi'] : null)
                            ->toArray();
                    @endphp
                    <div class="p-4 bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900"
                        wire:key="observasi-ugd-grafik-{{ $rjNo }}-{{ count($daftarTandaVital) }}"
                        x-data="{
                            chart: null,
                            initChart() {
                                const ctx = document.getElementById('observasiChart-{{ $rjNo }}');
                                if (!ctx || typeof Chart === 'undefined') return;
                                if (this.chart) {
                                    this.chart.destroy();
                                    this.chart = null;
                                }
                                this.chart = new Chart(ctx, {
                                    type: 'line',
                                    data: {
                                        labels: {{ Js::from($chartLabels) }},
                                        datasets: [{
                                                label: 'Suhu (°C)',
                                                data: {{ Js::from($chartSuhu) }},
                                                borderColor: 'rgba(54,162,235,1)',
                                                borderWidth: 2,
                                                fill: false
                                            },
                                            {
                                                label: 'Nadi (x/mnt)',
                                                data: {{ Js::from($chartNadi) }},
                                                borderColor: 'rgba(255,99,132,1)',
                                                borderWidth: 2,
                                                fill: false
                                            }
                                        ]
                                    },
                                    options: { scales: { y: { beginAtZero: false } } }
                                });
                            }
                        }" x-init="$nextTick(() => initChart())"
                        x-on:livewire:navigated.window="$nextTick(() => initChart())">
                        <p class="mb-2 text-base font-semibold text-body dark:text-gray-300">Grafik Suhu &amp; Nadi
                        </p>
                        <div wire:ignore>
                            <canvas id="observasiChart-{{ $rjNo }}"></canvas>
                        </div>
                    </div>
                @endif
                    </div>
                @endif

                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        @if ($this->diForm())
                            <p class="mr-auto text-sm text-muted dark:text-gray-400">Enter pindah ke isian berikutnya; Enter di isian terakhir menyimpan dan menutup.</p>
                            <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                            <x-primary-button type="button" wire:click="addObservasiLanjutan" wire:target="addObservasiLanjutan"
                                wire:loading.attr="disabled" class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="simpan" ukuran="w-5 h-5" /> Simpan</x-primary-button>
                        @else
                            <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                            @if (!$isFormLocked)
                                <x-primary-button type="button" wire:click="tambahEntri" wire:target="tambahEntri" wire:loading.attr="disabled"
                                    class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="tambah" ukuran="w-5 h-5" /> Isi Observasi Baru</x-primary-button>
                            @endif
                        @endif
                    </div>
                </div>
            </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

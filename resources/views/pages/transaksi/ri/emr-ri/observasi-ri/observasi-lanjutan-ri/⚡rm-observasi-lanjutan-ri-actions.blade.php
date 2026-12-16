<?php
// resources/views/pages/transaksi/ri/emr-ri/rm-observasi-lanjutan-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Ews\EwsDefault;
use App\Support\Ews\EwsMaster;
use App\Support\Ews\EwsSkor;
use App\Support\Options\ObservasiIntensifOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use Livewire\Attributes\On;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null; // konsisten dengan komponen obat & cairan

    /**
     * IRISAN dokumen: hanya `observasi.observasiLanjutan.tandaVital`.
     *
     * Dokumen `datadaftarri_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $daftarObservasiLanjutan = [];

    /*
     | Satu entri = TTV + parameter EWS. Kunci EWS (kesadaran, oksigen, dst.) ikut
     | disimpan datar di entri yang sama; hasil skornya di sub-array `ews`
     | (keluaran EwsSkor::hitung) supaya cetak/viewer tidak menghitung ulang.
     | Entri lama tanpa `ews` tetap sah — tampil "-".
     */
    public array $formEntryObservasi = [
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

    /*
     | ── JENIS OBSERVASI ──
     | UMUM = isian bawaan semua unit; INTENSIF menambah bagian khusus (GCS E/V/M, pupil, motorik,
     | ventilator, dst.). Disimpan PER ENTRI, jadi catatan ICU tetap utuh saat pasien pindah kamar.
     | Isian intensif sengaja di properti sendiri: updatedEwsVarian() mengosongkan kunci non-TTV
     | di $formEntryObservasi.
     */
    public string $jenisObservasi = ObservasiIntensifOptions::UMUM;
    public array $formIntensif = [];

    public string $ewsVarian = 'DEWASA';
    public ?int $umurHari = null;
    public ?int $umurBulan = null;
    public ?int $umurTahun = null;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-observasi-lanjutan-ri'];

    public function mount(): void
    {
        $this->registerAreas(['modal-observasi-lanjutan-ri']);
        $this->formIntensif = ObservasiIntensifOptions::kosong();
    }

    /*
     | ── EWS ──
     | Master dibaca lewat EwsMaster (cache 10 mnt). Bila DDL belum dijalankan,
     | master kosong → form EWS tidak muncul, TTV tetap bisa disimpan.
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
        $terakhir = collect($this->daftarObservasiLanjutan)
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
        foreach (array_keys($this->formEntryObservasi) as $kode) {
            if (!in_array($kode, self::KUNCI_TTV, true)) {
                $this->formEntryObservasi[$kode] = '';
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
        $this->daftarObservasiLanjutan = $data['observasi']['observasiLanjutan']['tandaVital'] ?? [];
    }

    public function hitungPratinjauEws(): void
    {
        if (!$this->ewsTersedia()) {
            $this->ewsPratinjau = null;
            return;
        }
        $adaIsi = collect($this->formEntryObservasi)->except(['waktuPemeriksaan', 'pemeriksa', 'cairan', 'tetesan'])->filter(fn($v) => $v !== '' && $v !== null)->isNotEmpty();
        $this->ewsPratinjau = $adaIsi
            ? EwsSkor::hitung($this->ewsVarian, $this->formEntryObservasi, $this->ewsMaster(), $this->umurBulan)
            : null;
    }

    public function updatedFormEntryObservasi(): void
    {
        $this->hitungPratinjauEws();
    }

    /** Pilihan awal = jenis pada entri terbaru pasien ini; belum ada entri → UMUM. */
    private function jenisObservasiTerakhir(): string
    {
        $terakhir = collect($this->daftarObservasiLanjutan)
            ->sortByDesc(fn($entri) => strtotime(str_replace('/', '-', $entri['waktuPemeriksaan'] ?? '')) ?: 0)
            ->first();
        $jenis = (string) ($terakhir['jenisObservasi'] ?? '');

        return array_key_exists($jenis, ObservasiIntensifOptions::JENIS) ? $jenis : ObservasiIntensifOptions::UMUM;
    }

    public function updatedJenisObservasi(string $jenis): void
    {
        if (!array_key_exists($jenis, ObservasiIntensifOptions::JENIS)) {
            $this->jenisObservasi = ObservasiIntensifOptions::UMUM;
        }
        $this->formIntensif = ObservasiIntensifOptions::kosong();
        $this->resetValidation();
    }

    /** E/V/M berubah → kotak GCS (total) ikut; V = T atau belum lengkap → total dikosongkan. */
    public function updatedFormIntensif(mixed $nilai, ?string $kunci = null): void
    {
        if (str_starts_with((string) $kunci, 'gcs.')) {
            $this->formEntryObservasi['gcs'] = (string) (ObservasiIntensifOptions::totalGcs($this->formIntensif['gcs']) ?? '');
            $this->hitungPratinjauEws();
        }
    }

    public function gcsDariKomponen(): bool
    {
        return $this->jenisObservasi === ObservasiIntensifOptions::INTENSIF
            && ObservasiIntensifOptions::hanyaTerisi($this->formIntensif['gcs'] ?? []) !== [];
    }

    /** Setelan ventilator dari entri terbaru yang mengisinya (urut waktu pemeriksaan, bukan urutan simpan). */
    private function ventilatorTerakhir(): ?array
    {
        $entri = collect($this->daftarObservasiLanjutan)
            ->filter(fn($entri) => !empty($entri['intensif']['ventilator']))
            ->sortByDesc(fn($entri) => strtotime(str_replace('/', '-', $entri['waktuPemeriksaan'] ?? '')) ?: 0)
            ->first();

        return $entri === null ? null : ['waktu' => $entri['waktuPemeriksaan'] ?? '-', 'setelan' => $entri['intensif']['ventilator']];
    }

    public function waktuVentilatorTerakhir(): ?string
    {
        return $this->ventilatorTerakhir()['waktu'] ?? null;
    }

    public function salinVentilatorTerakhir(): void
    {
        $terakhir = $this->ventilatorTerakhir();
        if ($this->isFormLocked || $terakhir === null) {
            return;
        }
        $kosong = ObservasiIntensifOptions::kosong()['ventilator'];
        $this->formIntensif['ventilator'] = array_merge($kosong, array_intersect_key($terakhir['setelan'], $kosong));
        $this->dispatch('toast', type: 'info', message: 'Setelan ventilator disalin dari ' . $terakhir['waktu'] . '. Periksa lagi sebelum Simpan.');
    }

    /** Aturan & label isian khusus intensif — semuanya opsional, hanya dicek bentuk & batasnya. */
    private function aturanIntensif(): array
    {
        if ($this->jenisObservasi !== ObservasiIntensifOptions::INTENSIF) {
            return [[], []];
        }

        $rules = [
            'formIntensif.pupil.kananUkuran' => 'nullable|numeric|between:1,10',
            'formIntensif.pupil.kiriUkuran' => 'nullable|numeric|between:1,10',
            'formIntensif.pupil.kananReaksi' => ['nullable', Rule::in(array_keys(ObservasiIntensifOptions::REAKSI_PUPIL))],
            'formIntensif.pupil.kiriReaksi' => ['nullable', Rule::in(array_keys(ObservasiIntensifOptions::REAKSI_PUPIL))],
            'formIntensif.posisi' => ['nullable', Rule::in(array_keys(ObservasiIntensifOptions::POSISI))],
            'formIntensif.cvp' => 'nullable|numeric|between:-20,60',
            'formIntensif.ekg' => 'nullable|string|max:100',
        ];
        $attributes = [
            'formIntensif.pupil.kananUkuran' => 'Ukuran pupil kanan',
            'formIntensif.pupil.kiriUkuran' => 'Ukuran pupil kiri',
            'formIntensif.pupil.kananReaksi' => 'Reaksi pupil kanan',
            'formIntensif.pupil.kiriReaksi' => 'Reaksi pupil kiri',
            'formIntensif.posisi' => 'Posisi',
            'formIntensif.cvp' => 'CVP',
            'formIntensif.ekg' => 'EKG',
        ];
        foreach (ObservasiIntensifOptions::GCS as $kode => $komponen) {
            // Salah satu E/V/M diisi → ketiganya wajib, supaya totalnya tidak setengah jadi.
            $rules["formIntensif.gcs.{$kode}"] = [$this->gcsDariKomponen() ? 'required' : 'nullable', Rule::in(array_keys($komponen['pilihan']))];
            $attributes["formIntensif.gcs.{$kode}"] = $komponen['label'];
        }
        foreach (ObservasiIntensifOptions::MOTORIK as $kode => $label) {
            $rules["formIntensif.motorik.{$kode}"] = ['nullable', Rule::in(ObservasiIntensifOptions::KEKUATAN_MOTORIK)];
            $attributes["formIntensif.motorik.{$kode}"] = 'Motorik ' . strtolower($label);
        }
        foreach (ObservasiIntensifOptions::VENTILATOR as $kode => $isian) {
            $rules["formIntensif.ventilator.{$kode}"] = isset($isian['min'])
                ? "nullable|numeric|between:{$isian['min']},{$isian['max']}"
                : 'nullable|string|max:30';
            $attributes["formIntensif.ventilator.{$kode}"] = $isian['label'];
        }

        return [$rules, $attributes];
    }

    protected function rules(): array
    {
        return [
            'jenisObservasi' => ['required', Rule::in(array_keys(ObservasiIntensifOptions::JENIS))],
            'formEntryObservasi.waktuPemeriksaan' => 'required|date_format:d/m/Y H:i:s',
            'formEntryObservasi.sistolik' => 'required|numeric',
            'formEntryObservasi.distolik' => 'required|numeric',
            'formEntryObservasi.frekuensiNafas' => 'required|numeric',
            'formEntryObservasi.frekuensiNadi' => 'required|numeric',
            'formEntryObservasi.suhu' => 'required|numeric',
            'formEntryObservasi.spo2' => 'required|numeric',
            'formEntryObservasi.spo2Skala2' => 'nullable|numeric',
            ...$this->aturanEws()[0],
            ...$this->aturanIntensif()[0],
        ];
    }

    protected function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'numeric' => ':attribute harus berupa angka.',
            'date_format' => ':attribute harus format dd/mm/yyyy hh:mm:ss.',
            'between' => ':attribute harus antara :min dan :max.',
            'max' => ':attribute maksimal :max karakter.',
            'in' => ':attribute tidak dikenal.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'jenisObservasi' => 'Jenis Observasi',
            'formEntryObservasi.waktuPemeriksaan' => 'Waktu Pemeriksaan',
            'formEntryObservasi.sistolik' => 'Sistolik',
            'formEntryObservasi.distolik' => 'Diastolik',
            'formEntryObservasi.frekuensiNafas' => 'Frekuensi Nafas',
            'formEntryObservasi.frekuensiNadi' => 'Frekuensi Nadi',
            'formEntryObservasi.suhu' => 'Suhu',
            'formEntryObservasi.spo2' => 'SpO₂',
            'formEntryObservasi.spo2Skala2' => 'SpO₂ skala 2',
            ...$this->aturanEws()[1],
            ...$this->aturanIntensif()[1],
        ];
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
            $rules["formEntryObservasi.{$kode}"] = $param['tipe'] === 'PILIHAN' ? 'required' : 'required|numeric';
            $attributes["formEntryObservasi.{$kode}"] = $param['param_desc'];
        }

        return [$rules, $attributes];
    }

    #[On('open-observasi-lanjutan-ri')]
    public function open(int $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }
        $this->riHdrNo = $riHdrNo;
        $this->resetForm();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        // Diisi SEBELUM tentukanUmurDanVarian() — fungsi itu membaca entri terakhir dari sini.
        $this->muatDariDokumen($data);

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo);
        $this->jenisObservasi = $this->jenisObservasiTerakhir();
        $this->tentukanUmurDanVarian($data['regNo'] ?? null);
        $this->setWaktuPemeriksaan();
        $this->incrementVersion('modal-observasi-lanjutan-ri');
    }

    public function setWaktuPemeriksaan(): void
    {
        $this->formEntryObservasi['waktuPemeriksaan'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $this->incrementVersion('modal-observasi-lanjutan-ri');
    }

    #[On('save-rm-observasi-lanjutan-ri')]
    public function addObservasiLanjutan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        $this->formEntryObservasi['pemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->validateWithToast();

        $intensif = $this->jenisObservasi === ObservasiIntensifOptions::INTENSIF
            ? ObservasiIntensifOptions::hanyaTerisi($this->formIntensif)
            : [];
        if (isset($intensif['gcs'])) {
            $this->formEntryObservasi['gcs'] = (string) (ObservasiIntensifOptions::totalGcs($intensif['gcs']) ?? '');
        }

        // Skor EWS dihitung SEKALI di sini dan disimpan bersama entri.
        $hasilEws = $this->ewsTersedia()
            ? EwsSkor::hitung($this->ewsVarian, $this->formEntryObservasi, $this->ewsMaster(), $this->umurBulan)
            : null;
        if ($hasilEws !== null && $hasilEws['frekuensiMenit'] !== null) {
            $hasilEws['pantauUlang'] = Carbon::createFromFormat('d/m/Y H:i:s', $this->formEntryObservasi['waktuPemeriksaan'])
                ->addMinutes($hasilEws['frekuensiMenit'])->format('d/m/Y H:i');
        }

        try {
            DB::transaction(function () use ($hasilEws, $intensif) {
                // 1. Lock row
                $this->lockRIRow($this->riHdrNo);

                // 2. Baca data terkini setelah lock
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                // 3. Inisialisasi struktur jika perlu
                $data['observasi']['observasiLanjutan']['tandaVital'] ??= [];

                // 4. Cek duplikasi waktu
                $exists = collect($data['observasi']['observasiLanjutan']['tandaVital'])->contains('waktuPemeriksaan', $this->formEntryObservasi['waktuPemeriksaan']);
                if ($exists) {
                    throw new \RuntimeException('Waktu pemeriksaan sudah ada.');
                }

                // 5. Tambah data
                $data['observasi']['observasiLanjutan']['tandaVital'][] = array_merge($this->formEntryObservasi, [
                    'sistolik' => (int) $this->formEntryObservasi['sistolik'],
                    'distolik' => (int) $this->formEntryObservasi['distolik'],
                    'frekuensiNafas' => (int) $this->formEntryObservasi['frekuensiNafas'],
                    'frekuensiNadi' => (int) $this->formEntryObservasi['frekuensiNadi'],
                    'suhu' => (float) $this->formEntryObservasi['suhu'],
                    'spo2' => (int) $this->formEntryObservasi['spo2'],
                    'gda' => $this->formEntryObservasi['gda'] === '' ? null : (float) $this->formEntryObservasi['gda'],
                    'gcs' => $this->formEntryObservasi['gcs'] === '' ? null : (int) $this->formEntryObservasi['gcs'],
                    'spo2Skala2' => $this->formEntryObservasi['spo2Skala2'] === '' ? null : (int) $this->formEntryObservasi['spo2Skala2'],
                    'ewsVarian' => $this->ewsVarian,
                    'ews' => $hasilEws,
                    'jenisObservasi' => $this->jenisObservasi,
                    ...($intensif === [] ? [] : ['intensif' => $intensif]),
                ]);

                // 6. Simpan JSON
                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // 7. Audit log
                $ringkasEws = $hasilEws === null ? '' : ' - EWS ' . $hasilEws['total'] . ' (' . ($hasilEws['kategori'] ?? '-') . ')';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Tambah Observasi Lanjutan — entri ' . ($this->formEntryObservasi['waktuPemeriksaan'] ?? '-') . $ringkasEws, 'MR');
            });

            $this->reset(['formEntryObservasi', 'ewsPratinjau']);
            $this->formIntensif = ObservasiIntensifOptions::kosong();
            $this->setWaktuPemeriksaan();
            $this->incrementVersion('modal-observasi-lanjutan-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'ttv');
            $pesan = 'Observasi berhasil disimpan.';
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

    public function removeObservasiLanjutan(string $waktuPemeriksaan): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        try {
            DB::transaction(function () use ($waktuPemeriksaan) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan.');
                }

                $data['observasi']['observasiLanjutan']['tandaVital'] = collect($data['observasi']['observasiLanjutan']['tandaVital'] ?? [])
                    ->reject(fn($r) => trim($r['waktuPemeriksaan'] ?? '') === trim($waktuPemeriksaan))
                    ->values()
                    ->all();

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->muatDariDokumen($data);

                // Audit log
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Observasi Lanjutan — entri ' . $waktuPemeriksaan, 'MR');
            });

            $this->incrementVersion('modal-observasi-lanjutan-ri');
            $this->dispatch('refresh-after-ri.saved', tab: 'observasi', subTab: 'ttv');
            $this->dispatch('toast', type: 'success', message: 'Observasi berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->daftarObservasiLanjutan = [];
        $this->reset(['formEntryObservasi', 'ewsPratinjau']);
        $this->formIntensif = ObservasiIntensifOptions::kosong();
    }
};
?>

<div>
    <div class="flex flex-col w-full"
        wire:key="{{ $this->renderKey('modal-observasi-lanjutan-ri', [$riHdrNo ?? 'new']) }}">
        <div
            class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

            @if ($isFormLocked)
                <div
                    class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                    </svg>
                    EMR terkunci — data tidak dapat diubah.
                </div>
            @endif

            {{-- FORM INPUT --}}
            @if (!$isFormLocked)
                <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">
                    {{-- JENIS OBSERVASI: dipilih perawat; pilihan awal mengikuti entri terakhir. INTENSIF memunculkan bagian khusus di bawah TTV. --}}
                    <div class="flex flex-wrap items-center gap-2 pb-3 mb-3 border-b border-hairline dark:border-gray-700">
                        <span class="text-sm font-semibold text-body dark:text-gray-300">Jenis Observasi</span>
                        <x-select-input wire:model.live="jenisObservasi" class="!w-auto" aria-label="Jenis Observasi">
                            @foreach (ObservasiIntensifOptions::JENIS as $kodeJenis => $labelJenis)
                                <option value="{{ $kodeJenis }}">{{ $labelJenis }}</option>
                            @endforeach
                        </x-select-input>
                        <span class="text-xs text-muted dark:text-gray-400">Pilih Intensif untuk menampilkan isian tambahan.</span>
                    </div>

                    {{-- BARIS EWS: parameter tambahan varian aktif (dari master, bukan hard-code) — skor dihitung
                         otomatis saat Simpan. Enter di dalam baris ini pindah ke field berikutnya; di field terakhir turun ke baris TTV.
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
                        <div class="pb-3 mb-3 border-b border-hairline dark:border-gray-700"
                            x-on:keydown.enter.prevent="
                                const sel = 'input:not([type=hidden]), select';
                                if (!$event.target.matches(sel)) return;
                                const els = [...$el.querySelectorAll(sel)].filter(x => !x.disabled && x.offsetParent !== null);
                                const i = els.indexOf($event.target);
                                if (i > -1 && i < els.length - 1) { els[i + 1].focus() } else { $refs.olWaktu?.focus() }">
                            <div class="flex flex-wrap items-center gap-2 mb-2">
                                <span class="text-sm font-semibold text-body dark:text-gray-300">Skor EWS</span>
                                <x-select-input wire:model.live="ewsVarian" class="!w-auto">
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
                            <div class="grid gap-2 items-stretch {{ $ewsGridKelas }}">
                                @foreach ($ewsParamTambahan as $kode => $param)
                                    <div class="flex flex-col {{ ($ewsLebar[$kode] ?? 1) === 2 ? 'col-span-2' : '' }}"
                                        wire:key="ews-field-{{ $ewsVarian }}-{{ $kode }}">
                                        <x-input-label class="mb-1">{{ $param['param_desc'] }}{{ ($param['wajib'] ?? '1') === '1' ? ' *' : '' }}</x-input-label>
                                        @if ($param['tipe'] === 'PILIHAN')
                                            <x-select-input wire:model.live="formEntryObservasi.{{ $kode }}" class="w-full mt-auto"
                                                :error="$errors->has('formEntryObservasi.' . $kode)" :id="$loop->first ? 'ews-ri-first' : null">
                                                <option value="">— pilih —</option>
                                                @foreach ($param['pilihan'] as $pilihanKode => $pilihanLabel)
                                                    <option value="{{ $pilihanKode }}">{{ $pilihanLabel }}</option>
                                                @endforeach
                                            </x-select-input>
                                        @else
                                            <x-text-input wire:model.blur="formEntryObservasi.{{ $kode }}" type="number" step="0.1"
                                                placeholder="{{ $param['satuan'] ?? '' }}" class="w-full mt-auto"
                                                :error="$errors->has('formEntryObservasi.' . $kode)" :id="$loop->first ? 'ews-ri-first' : null" />
                                        @endif
                                        <x-input-error :messages="$errors->get('formEntryObservasi.' . $kode)" class="mt-1" />
                                    </div>
                                    @if ($kode === 'oksigen')
                                        <div class="flex flex-col" wire:key="ews-field-{{ $ewsVarian }}-alatOksigen">
                                            <x-input-label class="mb-1">Alat O₂ / lpm</x-input-label>
                                            <x-text-input wire:model="formEntryObservasi.alatOksigen" placeholder="NRBM 10 lpm" class="w-full mt-auto" />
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
                    @endif

                    {{-- SATU BARIS: Waktu Pemeriksaan, Cairan, Tetesan, lalu semua nilai numerik.
                         15 kolom di layar lebar (waktu 3 + cairan 2 + tetesan 2 + 8 field @1) — di layar sempit membungkus.
                         Tiap sel flex-col + input mt-auto: label boleh 1 atau 2 baris, kotak input tetap rata bawah.
                         Enter-chain (pola e-resep): waktu → cairan → tetesan → sistolik → ... → gcs → simpan. --}}
                    <div class="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-[repeat(15,minmax(0,1fr))] gap-2 items-stretch">
                        <div class="flex flex-col col-span-2 xl:col-span-3">
                            <x-input-label value="Waktu Pemeriksaan *" class="mb-1" />
                            <div class="flex items-center gap-1 mt-auto">
                                <x-text-input wire:model="formEntryObservasi.waktuPemeriksaan"
                                    placeholder="dd/mm/yyyy HH:ii:ss" class="flex-1" x-ref="olWaktu"
                                    x-init="$nextTick(() => (document.getElementById('ews-ri-first') ?? $el).focus())"
                                    x-on:keydown.enter.prevent="$refs.olCairan.focus()" />
                                <x-now-button wire:click.prevent="setWaktuPemeriksaan" />
                            </div>
                            <x-input-error :messages="$errors->get('formEntryObservasi.waktuPemeriksaan')" class="mt-1" />
                        </div>
                        <div class="flex flex-col col-span-2 xl:col-span-2">
                            <x-input-label value="Cairan" class="mb-1" />
                            <x-text-input wire:model="formEntryObservasi.cairan" placeholder="Jenis cairan"
                                class="w-full mt-auto" x-ref="olCairan"
                                x-on:keydown.enter.prevent="$refs.olTetesan.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.cairan')" class="mt-1" />
                        </div>
                        <div class="flex flex-col xl:col-span-2">
                            <x-input-label class="mb-1">Tetesan<br>(tetes/menit)</x-input-label>
                            <x-text-input wire:model="formEntryObservasi.tetesan" placeholder="Tetesan/menit"
                                class="w-full mt-auto" x-ref="olTetesan"
                                x-on:keydown.enter.prevent="$refs.olSistolik.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.tetesan')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">Sistolik<br>(mmHg)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.sistolik" type="number"
                                class="w-full mt-auto" x-ref="olSistolik"
                                x-on:keydown.enter.prevent="$refs.olDistolik.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.sistolik')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">Diastolik<br>(mmHg)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.distolik" type="number"
                                class="w-full mt-auto" x-ref="olDistolik"
                                x-on:keydown.enter.prevent="$refs.olNadi.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.distolik')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">Nadi<br>(x/mnt)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.frekuensiNadi" type="number"
                                class="w-full mt-auto" x-ref="olNadi"
                                x-on:keydown.enter.prevent="$refs.olNafas.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.frekuensiNadi')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">Nafas<br>(x/mnt)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.frekuensiNafas" type="number"
                                class="w-full mt-auto" x-ref="olNafas"
                                x-on:keydown.enter.prevent="$refs.olSuhu.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.frekuensiNafas')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">Suhu<br>(°C)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.suhu" type="number"
                                step="0.1" class="w-full mt-auto" x-ref="olSuhu"
                                x-on:keydown.enter.prevent="$refs.olSpo2.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.suhu')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">SpO₂<br>(%)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.spo2" type="number"
                                class="w-full mt-auto" x-ref="olSpo2"
                                x-on:keydown.enter.prevent="$refs.olGda.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.spo2')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">GDA<br>(mg/dL)</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.gda" type="number"
                                step="0.1" class="w-full mt-auto" x-ref="olGda"
                                x-on:keydown.enter.prevent="$refs.olGcs.focus()" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.gda')" class="mt-1" />
                        </div>
                        <div class="flex flex-col">
                            <x-input-label class="mb-1">GCS<br>&nbsp;</x-input-label>
                            <x-text-input wire:model.blur="formEntryObservasi.gcs" type="number"
                                class="w-full mt-auto" x-ref="olGcs" :disabled="$this->gcsDariKomponen()"
                                x-on:keydown.enter.prevent="const intensif = document.getElementById('intensif-ri-first'); if (intensif) { intensif.focus() } else { $el.blur(); $wire.addObservasiLanjutan() }" />
                            <x-input-error :messages="$errors->get('formEntryObservasi.gcs')" class="mt-1" />
                        </div>
                    </div>

                    {{-- KHUSUS INTENSIF: semua opsional. Enter pindah ke isian berikutnya; di isian terakhir = Simpan. --}}
                    @if ($jenisObservasi === ObservasiIntensifOptions::INTENSIF)
                        <div class="pt-3 mt-3 space-y-3 border-t border-hairline dark:border-gray-700" wire:key="observasi-intensif-ri"
                            x-on:keydown.enter.prevent="
                                const sel = 'input:not([type=hidden]), select';
                                if (!$event.target.matches(sel)) return;
                                const els = [...$el.querySelectorAll(sel)].filter(x => !x.disabled && x.offsetParent !== null);
                                const i = els.indexOf($event.target);
                                if (i > -1 && i < els.length - 1) { els[i + 1].focus() } else { $event.target.blur(); $wire.addObservasiLanjutan() }">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-body dark:text-gray-300">Khusus Intensif</span>
                                <span class="text-xs text-muted dark:text-gray-400">Isi yang diperiksa saja. E, V, M terisi: GCS dihitung otomatis; V = T (terintubasi): total GCS dikosongkan.</span>
                            </div>

                            <div class="grid items-stretch grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-8">
                                @foreach (ObservasiIntensifOptions::GCS as $kode => $komponen)
                                    <div class="flex flex-col" wire:key="intensif-gcs-{{ $kode }}">
                                        <x-input-label class="mb-1" :value="$komponen['label']" />
                                        <x-select-input wire:model.live="formIntensif.gcs.{{ $kode }}" class="w-full mt-auto"
                                            :error="$errors->has('formIntensif.gcs.' . $kode)" :id="$loop->first ? 'intensif-ri-first' : null">
                                            <option value="">—</option>
                                            @foreach ($komponen['pilihan'] as $nilaiPilihan => $labelPilihan)
                                                <option value="{{ $nilaiPilihan }}">{{ $labelPilihan }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('formIntensif.gcs.' . $kode)" class="mt-1" />
                                    </div>
                                @endforeach
                                @foreach (['kanan' => 'Pupil kanan', 'kiri' => 'Pupil kiri'] as $sisi => $labelSisi)
                                    <div class="flex flex-col" wire:key="intensif-pupil-ukuran-{{ $sisi }}">
                                        <x-input-label class="mb-1" :value="$labelSisi . ' (mm)'" />
                                        <x-text-input wire:model="formIntensif.pupil.{{ $sisi }}Ukuran" type="number" step="0.5"
                                            class="w-full mt-auto" :error="$errors->has('formIntensif.pupil.' . $sisi . 'Ukuran')" />
                                        <x-input-error :messages="$errors->get('formIntensif.pupil.' . $sisi . 'Ukuran')" class="mt-1" />
                                    </div>
                                    <div class="flex flex-col" wire:key="intensif-pupil-reaksi-{{ $sisi }}">
                                        <x-input-label class="mb-1" :value="'Reaksi ' . $sisi" />
                                        <x-select-input wire:model="formIntensif.pupil.{{ $sisi }}Reaksi" class="w-full mt-auto"
                                            :error="$errors->has('formIntensif.pupil.' . $sisi . 'Reaksi')">
                                            <option value="">—</option>
                                            @foreach (ObservasiIntensifOptions::REAKSI_PUPIL as $nilaiPilihan => $labelPilihan)
                                                <option value="{{ $nilaiPilihan }}">{{ $labelPilihan }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('formIntensif.pupil.' . $sisi . 'Reaksi')" class="mt-1" />
                                    </div>
                                @endforeach
                                <div class="flex flex-col">
                                    <x-input-label class="mb-1" value="Posisi" />
                                    <x-select-input wire:model="formIntensif.posisi" class="w-full mt-auto" :error="$errors->has('formIntensif.posisi')">
                                        <option value="">—</option>
                                        @foreach (ObservasiIntensifOptions::POSISI as $nilaiPilihan => $labelPilihan)
                                            <option value="{{ $nilaiPilihan }}">{{ $labelPilihan }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('formIntensif.posisi')" class="mt-1" />
                                </div>
                                @foreach (ObservasiIntensifOptions::MOTORIK as $kode => $labelMotorik)
                                    <div class="flex flex-col" wire:key="intensif-motorik-{{ $kode }}">
                                        <x-input-label class="mb-1" :value="'Motorik ' . strtolower($labelMotorik)" />
                                        <x-select-input wire:model="formIntensif.motorik.{{ $kode }}" class="w-full mt-auto"
                                            :error="$errors->has('formIntensif.motorik.' . $kode)">
                                            <option value="">—</option>
                                            @foreach (ObservasiIntensifOptions::KEKUATAN_MOTORIK as $nilaiPilihan)
                                                <option value="{{ $nilaiPilihan }}">{{ $nilaiPilihan }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('formIntensif.motorik.' . $kode)" class="mt-1" />
                                    </div>
                                @endforeach
                                <div class="flex flex-col">
                                    <x-input-label class="mb-1" value="CVP (cmH₂O)" />
                                    <x-text-input wire:model="formIntensif.cvp" type="number" step="0.5" class="w-full mt-auto"
                                        :error="$errors->has('formIntensif.cvp')" />
                                    <x-input-error :messages="$errors->get('formIntensif.cvp')" class="mt-1" />
                                </div>
                                <div class="flex flex-col col-span-2 xl:col-span-3">
                                    <x-input-label class="mb-1" value="EKG" />
                                    <x-text-input wire:model="formIntensif.ekg" maxlength="100" placeholder="Irama / gambaran EKG" class="w-full mt-auto"
                                        :error="$errors->has('formIntensif.ekg')" />
                                    <x-input-error :messages="$errors->get('formIntensif.ekg')" class="mt-1" />
                                </div>
                            </div>

                            @php $waktuVentilatorTerakhir = $this->waktuVentilatorTerakhir(); @endphp
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-body dark:text-gray-300">Ventilator</span>
                                @if ($waktuVentilatorTerakhir)
                                    <x-secondary-button type="button" wire:click.prevent="salinVentilatorTerakhir" wire:loading.attr="disabled"
                                        wire:target="salinVentilatorTerakhir">
                                        Salin setelan {{ $waktuVentilatorTerakhir }}
                                    </x-secondary-button>
                                @endif
                            </div>
                            <div class="grid items-stretch grid-cols-2 gap-2 md:grid-cols-5 xl:grid-cols-9">
                                @foreach (ObservasiIntensifOptions::VENTILATOR as $kode => $isian)
                                    <div class="flex flex-col" wire:key="intensif-ventilator-{{ $kode }}">
                                        <x-input-label class="mb-1" :value="$isian['label']" />
                                        <x-text-input wire:model="formIntensif.ventilator.{{ $kode }}" :type="isset($isian['min']) ? 'number' : 'text'"
                                            step="0.1" maxlength="30" :placeholder="$isian['satuan']" class="w-full mt-auto"
                                            :error="$errors->has('formIntensif.ventilator.' . $kode)" />
                                        <x-input-error :messages="$errors->get('formIntensif.ventilator.' . $kode)" class="mt-1" />
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                </div>
            @endif

            {{-- TABEL DATA --}}
            @php
                $daftarObs = $daftarObservasiLanjutan;
                $sortedObs = collect($daftarObs)
                    ->sortByDesc(
                        fn($item) => Carbon::createFromFormat(
                            'd/m/Y H:i:s',
                            $item['waktuPemeriksaan'] ?? '01/01/2000 00:00:00',
                        )->timestamp,
                    )
                    ->values();
            @endphp

            <div
                class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center justify-between px-4 py-3 border-b border-hairline dark:border-gray-700">
                    <h3 class="text-sm font-semibold text-body dark:text-gray-300">Riwayat Observasi Lanjutan
                    </h3>
                    <x-badge variant="gray">{{ count($daftarObs) }} item</x-badge>
                </div>
                <div class="overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
                    <table class="min-w-full text-sm">
                        <thead class="bg-surface-card dark:bg-gray-800">
                            <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">No</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Waktu / Pemeriksa</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Cairan / Tetesan</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Tanda Vital</th>
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">EWS / Pantau Ulang</th>
                                @if (!$isFormLocked)
                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center w-20">Hapus</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($sortedObs as $item)
                                @php
                                    $ewsItem = is_array($item['ews'] ?? null) && !empty($item['ews']['tersedia']) ? $item['ews'] : null;
                                    $ewsRinci = $ewsItem
                                        ? collect($ewsItem['per'] ?? [])->map(fn($p) => $p['desc'] . ': ' . ($p['skor'] ?? '-'))->implode(' · ')
                                        : '';
                                    $ewsSkorSel = function (string $kode) use ($ewsItem): string {
                                        if (!$ewsItem || !array_key_exists($kode, $ewsItem['per'] ?? [])) {
                                            return '';
                                        }
                                        $skor = $ewsItem['per'][$kode]['skor'];
                                        return '<span class="ml-1 inline-block px-1 rounded text-xs font-semibold ' . EwsSkor::skorKelas($skor) . '" title="skor EWS ' . e($ewsItem['per'][$kode]['desc']) . '">' . ($skor ?? '?') . '</span>';
                                    };
                                @endphp
                                <tr wire:key="obs-{{ $item['waktuPemeriksaan'] ?? '' }}"
                                    class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                    <td class="px-4 py-3 text-muted dark:text-gray-400">{{ $loop->iteration }}
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div class="font-mono">{{ $item['waktuPemeriksaan'] ?? '-' }}</div>
                                        <div class="text-xs text-muted-soft">{{ $item['pemeriksa'] ?? '-' }}</div>
                                        @if (($item['jenisObservasi'] ?? '') === ObservasiIntensifOptions::INTENSIF)
                                            <x-badge variant="info">Intensif</x-badge>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div>{{ filled($item['cairan'] ?? null) ? $item['cairan'] : '-' }}</div>
                                        <div class="text-xs text-muted-soft">{{ filled($item['tetesan'] ?? null) ? $item['tetesan'] . ' gtt/mnt' : '-' }}</div>
                                    </td>
                                    {{-- Tanda vital dalam satu sel: atas TD · Nadi · Nafas; bawah Suhu · SpO₂/O₂ · GDA · GCS/Kesadaran. Badge kecil = skor EWS per parameter. --}}
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div class="flex flex-wrap items-center gap-x-3">
                                            <span>Tekanan darah <b>{{ ($item['sistolik'] ?? '-') . '/' . ($item['distolik'] ?? '-') }}</b> <span class="text-xs text-muted-soft">mmHg</span>{!! $ewsSkorSel('sistolik') !!}{!! $ewsSkorSel('distolik') !!}</span>
                                            <span>Nadi <b>{{ $item['frekuensiNadi'] ?? '-' }}</b> <span class="text-xs text-muted-soft">x/mnt</span>{!! $ewsSkorSel('frekuensiNadi') !!}</span>
                                            <span>Nafas <b>{{ $item['frekuensiNafas'] ?? '-' }}</b> <span class="text-xs text-muted-soft">x/mnt</span>{!! $ewsSkorSel('frekuensiNafas') !!}</span>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-x-3">
                                            <span>Suhu <b>{{ $item['suhu'] ?? '-' }}</b> <span class="text-xs text-muted-soft">°C</span>{!! $ewsSkorSel('suhu') !!}</span>
                                            <span>SpO₂ <b>{{ $item['spo2'] ?? '-' }}</b> <span class="text-xs text-muted-soft">%</span>@if (filled($item['spo2Skala2'] ?? null)) <span title="SpO₂ skala 2">(S2 {{ $item['spo2Skala2'] }})</span>@endif{!! $ewsSkorSel('spo2') !!}{!! $ewsSkorSel('spo2Skala2') !!}
                                                · @if (($item['oksigen'] ?? '') === 'O2') O₂ {{ $item['alatOksigen'] ?? '' }} @elseif (($item['oksigen'] ?? '') === 'ROOM_AIR') Room air @else - @endif{!! $ewsSkorSel('oksigen') !!}</span>
                                            <span>GDA <b>{{ filled($item['gda'] ?? null) ? $item['gda'] : '-' }}</b> <span class="text-xs text-muted-soft">mg/dL</span></span>
                                            <span>GCS <b>{{ filled($item['gcs'] ?? null) ? $item['gcs'] : '-' }}</b> · {{ filled($item['kesadaran'] ?? null) ? $item['kesadaran'] : '-' }}{!! $ewsSkorSel('kesadaran') !!}</span>
                                        </div>
                                        @foreach (ObservasiIntensifOptions::ringkas($item['intensif'] ?? null) as $judulRingkas => $isiRingkas)
                                            <div class="max-w-3xl text-sm whitespace-normal"><span class="text-muted dark:text-gray-400">{{ $judulRingkas }}</span> {{ $isiRingkas }}</div>
                                        @endforeach
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        @if ($ewsItem)
                                            <span class="inline-flex items-center justify-center min-w-8 h-7 px-2 rounded font-bold {{ EwsSkor::warnaKelas($ewsItem['warna'] ?? null) }}"
                                                title="{{ $ewsRinci }}">{{ $ewsItem['total'] }}</span>
                                            <span class="text-xs text-muted-soft">{{ $ewsItem['kategori'] ?? '-' }}{{ ($ewsItem['varian'] ?? '') !== 'DEWASA' ? ' · ' . $ewsItem['varian'] : '' }}</span>
                                            @if (!empty($ewsItem['pantauUlang']))
                                                <div class="text-xs text-muted-soft">ulang <span class="font-mono">{{ $ewsItem['pantauUlang'] }}</span> ({{ $ewsItem['frekuensi'] ?? '' }})</div>
                                            @endif
                                            @if (empty($ewsItem['lengkap']))
                                                <div class="text-xs text-warning-deep" title="{{ implode(', ', $ewsItem['kurang'] ?? []) }}">belum lengkap</div>
                                            @endif
                                        @else
                                            -
                                        @endif
                                    </td>
                                    @if (!$isFormLocked)
                                        <td class="px-4 py-3 text-center">
                                            <x-hapus-button wire:click.prevent="removeObservasiLanjutan('{{ $item['waktuPemeriksaan'] }}')" confirm="Hapus data observasi ini?" />
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $isFormLocked ? 5 : 6 }}"
                                        class="px-4 py-8 text-center text-muted-soft">
                                        <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none"
                                            stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                                d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                        Belum ada data observasi lanjutan
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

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

        </div>
    </div>
</div>

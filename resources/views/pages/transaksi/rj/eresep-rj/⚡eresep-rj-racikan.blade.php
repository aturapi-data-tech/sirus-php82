<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Illuminate\Support\Facades\DB;
use App\Support\Options\RacikanOptions;
use Livewire\Attributes\On;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: hanya cabang `eresepRacikan`. Isian sel tabel ada di `$isianRacikan`.
     *
     * Dokumen `datadaftarpolirj_json` utuh tidak disimpan di properti publik — ikut snapshot
     * Livewire tiap request. Penyimpanan tetap membaca ulang dokumen dari DB lalu mem-patch
     * key `eresepRacikan` saja.
     */
    public array $eresepRacikan = [];

    /** Penanda kunjungan sudah dimuat. */
    public bool $dokumenTermuat = false;
    public array $formEresepRacikan = [];
    public string $noRacikan = 'R1';

    /** Isian sel tabel per baris — terpisah dari dokumen supaya ketikan yang belum di-Enter tidak ikut tersimpan saat obat lain disimpan. */
    public array $isianRacikan = [];

    // renderVersions
    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->eresepRacikan = $data['eresepRacikan'] ?? [];
        $this->muatIsianRacikan();
    }

    private function muatIsianRacikan(): void
    {
        $this->isianRacikan = RacikanOptions::isianList($this->eresepRacikan ?? []);
    }
    protected array $renderAreas = ['eresep-racikan-rj'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['eresep-racikan-rj']);
        $this->findData($this->rjNo);
    }

    /* ===============================
     | OPEN ERESEP RACIKAN RJ
     =============================== */
    #[On('open-eresep-racikan-rj')]
    public function openEresepRacikan(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;

        $this->resetForm();
        $this->resetValidation();

        $this->findData($rjNo);

        // 🔥 INCREMENT: Refresh seluruh area eresep racikan
        $this->incrementVersion('eresep-racikan-rj');
    }

    /* ===============================
     | FIND DATA
     =============================== */
    protected function findData($rjNo): void
    {
        if ($this->checkRJStatus($rjNo)) {
            $this->isFormLocked = true;
        }

        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan.');
            return;
        }

        $this->rjNo = $rjNo;
        $this->muatDariDokumen($data);
        $this->dokumenTermuat = true;
    }

    /* ===============================
     | SYNC JSON — private helper
     | Dipanggil dari dalam transaksi yang sudah ada lockRJRow()-nya.
     | Tidak membungkus transaction/lock sendiri.
     =============================== */
    private function syncEresepRacikanJson(): void
    {
        $data = $this->findDataRJ($this->rjNo) ?? [];

        if (empty($data)) {
            throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
        }

        // Patch hanya key 'eresepRacikan' — key lain tidak tersentuh
        $data['eresepRacikan'] = $this->eresepRacikan;

        $this->updateJsonRJ($this->rjNo, $data);
        $this->muatDariDokumen($data);
    }

    /* ===============================
     | SAVE — standalone (tombol simpan manual / external call)
     =============================== */
    public function save(): void
    {
        // 1. Read-only guard — selalu dengan toast
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only, tidak dapat menyimpan.');
            return;
        }

        // 2. Guard: properti lokal belum ter-load
        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        try {
            DB::transaction(function () {
                // 3. Lock row di DB (SELECT FOR UPDATE) — cegah race condition
                $this->lockRJRow($this->rjNo);

                // 4. Sync JSON via helper
                $this->syncEresepRacikanJson();
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | LOV SELECTED — DARI livewire:lov.product.lov-product
     =============================== */
    #[On('lov.selected.eresepRjObatRacikan')]
    public function eresepRjObatRacikan(string $target, array $payload): void
    {
        $this->addProduct($payload['product_id'], $payload['product_name'], (float) ($payload['sales_price'] ?? 0));
    }

    /* ===============================
     | ADD PRODUCT (dari LOV) — hanya set draft form, belum simpan ke DB
     =============================== */
    #[Authorize('rj.emr.tulisEresep')]
    public function addProduct(string $productId, string $productName, float $salesPrice): void
    {
        $this->formEresepRacikan = [
            'productId' => $productId,
            'productName' => $productName,
            'jenisKeterangan' => 'Racikan',
            'sedia' => 1,
            'dosis' => '', // angka dosis, mis. 5 atau 1/2
            'takar' => '', // satuan dosis: mg / g / ml / tablet / kapsul
            'qty' => '', // Jml racikan jadi, mis. 60
            'catatan' => '', // bentuk: Kapsul / Puyer / Salep / Sirup
            'catatanKhusus' => '', // signa
            'noRacikan' => $this->noRacikan,
            'signaX' => 1,
            'signaHari' => 1,
            'productPrice' => $salesPrice,
        ];

        // 🔥 INCREMENT: Refresh area untuk tampilkan form input
        $this->incrementVersion('eresep-racikan-rj');
    }

    protected function rules(): array
    {
        return ['formEresepRacikan.productName' => 'required'] + RacikanOptions::aturanBahan('formEresepRacikan.') + RacikanOptions::aturanRacikan('formEresepRacikan.');
    }

    protected function messages(): array
    {
        return RacikanOptions::pesan();
    }

    protected function validationAttributes(): array
    {
        return ['formEresepRacikan.productName' => 'Nama obat'] + RacikanOptions::namaIsian('formEresepRacikan.');
    }

    /* ===============================
     | INSERT PRODUCT
     =============================== */
    #[Authorize('rj.emr.tulisEresep')]
    public function insertProduct(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $this->formEresepRacikan = RacikanOptions::rapikanIsian($this->formEresepRacikan);
        $this->validate();

        $noRacikan = (string) $this->formEresepRacikan['noRacikan'];
        $pembagianDosis = RacikanOptions::pembagianRacikan($this->eresepRacikan ?? [], $noRacikan) ?? 'perUnit';
        $teksDosis = RacikanOptions::teksDosis($this->formEresepRacikan['dosis'], $this->formEresepRacikan['takar'], $pembagianDosis);

        // Jml, bentuk & signa milik racikannya, bukan bahan ini: disimpan di bahan terakhir nomor racikan itu.
        $nilaiDiisi = array_filter([
            'qty' => trim((string) ($this->formEresepRacikan['qty'] ?? '')),
            'catatan' => trim((string) ($this->formEresepRacikan['catatan'] ?? '')),
            'catatanKhusus' => trim((string) ($this->formEresepRacikan['catatanKhusus'] ?? '')),
        ], fn($nilai) => $nilai !== '');

        try {
            DB::transaction(function () use ($noRacikan, $pembagianDosis, $teksDosis, $nilaiDiisi) {
                // 1. Lock row dulu
                $this->lockRJRow($this->rjNo);

                // 2. Insert ke tabel transaksi
                $lastInserted = DB::table('rstxn_rjobatracikans')->select(DB::raw('nvl(max(rjobat_dtl)+1,1) as rjobat_dtl_max'))->first();

                DB::table('rstxn_rjobatracikans')->insert([
                    'rjobat_dtl' => $lastInserted->rjobat_dtl_max,
                    'rj_no' => $this->rjNo,
                    // Kode obat ikut disimpan — dipakai "Ambil dari Racikan" di Administrasi Obat RJ
                    'product_id' => $this->formEresepRacikan['productId'] ?: null,
                    'product_name' => $this->formEresepRacikan['productName'],
                    'sedia' => $this->formEresepRacikan['sedia'],
                    'dosis' => $teksDosis,
                    'qty' => null,
                    'catatan' => null,
                    'catatan_khusus' => null,
                    'no_racikan' => $this->formEresepRacikan['noRacikan'],
                    'rj_takar' => null,
                    'exp_date' => now()->addDays(30),
                    'etiket_status' => 1,
                ]);

                // 3. Tambah ke array lokal
                $this->eresepRacikan[] = [
                    'jenisKeterangan' => 'Racikan',
                    'productId' => $this->formEresepRacikan['productId'],
                    'productName' => $this->formEresepRacikan['productName'],
                    'sedia' => $this->formEresepRacikan['sedia'],
                    'dosis' => $teksDosis, // angka + satuan, mis. "5 mg" / "3 tablet dibagi rata"
                    'pembagianDosis' => $pembagianDosis, // Dosis untuk: perUnit / dibagiRata (tidak ada di racikan lama)
                    'takar' => '', // dikosongkan: cetakan membacanya sebagai satuan hasil ("Jml Racikan 60 …")
                    'qty' => '', // Jml racikan; diisi susunNilaiRacikan() di bahan terakhir
                    'catatan' => '', // bentuk; idem
                    'catatanKhusus' => '', // signa; idem
                    'noRacikan' => $this->formEresepRacikan['noRacikan'],
                    'signaX' => $this->formEresepRacikan['signaX'],
                    'signaHari' => $this->formEresepRacikan['signaHari'],
                    'productPrice' => 0,
                    'rjObatDtl' => $lastInserted->rjobat_dtl_max,
                    'rjNo' => $this->rjNo,
                ];

                $this->eresepRacikan = RacikanOptions::susunNilaiRacikan($this->eresepRacikan, $noRacikan, $nilaiDiisi);
                $this->simpanRacikanKeTabel($noRacikan);

                // 4. Sync JSON — row sudah di-lock, tidak perlu lock/transaction lagi
                $this->syncEresepRacikanJson();
            });

            $this->afterSave('Obat racikan berhasil ditambahkan.');
            $this->reset('formEresepRacikan');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UPDATE PRODUCT
     =============================== */
    #[Authorize('rj.emr.tulisEresep')]
    public function updateProduct(int $rjobatDtl, ?string $dosis, ?string $takar): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $bahan = collect($this->eresepRacikan ?? [])->first(fn($bahan) => (string) ($bahan['rjObatDtl'] ?? '') === (string) $rjobatDtl);
        if (!$bahan) {
            $this->dispatch('toast', type: 'error', message: 'Obat racikan tidak ditemukan.');
            return;
        }

        $noRacikan = (string) ($bahan['noRacikan'] ?? '');
        $pembagianDosis = RacikanOptions::pembagianRacikan($this->eresepRacikan, $noRacikan);
        if ($pembagianDosis === null) {
            $this->dispatch('toast', type: 'error', message: "Pilih dulu \"Dosis untuk\" pada racikan {$noRacikan}.");
            return;
        }

        $isian = RacikanOptions::rapikanIsian(compact('dosis', 'takar'));
        // Dosis diketik lebih dulu, Satuan belum dipilih: ditunggu, keterangannya tampil di bawah nama obat.
        if (filled($isian['dosis']) && blank($isian['takar']) && blank(RacikanOptions::isianBahan($bahan)['takar'])) {
            return;
        }
        $validator = validator($isian, RacikanOptions::aturanBahan(), RacikanOptions::pesan(), RacikanOptions::namaIsian());

        if ($validator->fails()) {
            $this->dispatch('toast', type: 'error', message: $validator->errors()->first());
            return;
        }

        $teksDosis = RacikanOptions::teksDosis($isian['dosis'], $isian['takar'], $pembagianDosis);
        if ($teksDosis === ($bahan['dosis'] ?? '') && blank($bahan['takar'] ?? '') && ($bahan['pembagianDosis'] ?? null) === $pembagianDosis) {
            return;
        }
        // Tabel tidak dimuat ulang (dokter sedang mengetik di kotak berikutnya); hanya baris ini yang dirapikan.
        $urutanBahan = collect($this->eresepRacikan)->search(fn($baris) => (string) ($baris['rjObatDtl'] ?? '') === (string) $rjobatDtl);
        $isianLayar = $this->isianRacikan;
        $isianLayar[$urutanBahan] = array_merge($isianLayar[$urutanBahan] ?? [], $isian);

        try {
            DB::transaction(function () use ($rjobatDtl, $teksDosis, $pembagianDosis) {
                $this->lockRJRow($this->rjNo);

                DB::table('rstxn_rjobatracikans')
                    ->where('rjobat_dtl', $rjobatDtl)
                    ->where('rj_no', $this->rjNo)
                    ->update([
                        'dosis' => $teksDosis,
                        'rj_takar' => null,
                    ]);

                foreach ($this->eresepRacikan as &$item) {
                    if ((string) ($item['rjObatDtl'] ?? '') === (string) $rjobatDtl) {
                        $item['dosis'] = $teksDosis;
                        $item['pembagianDosis'] = $pembagianDosis;
                        $item['takar'] = '';
                        break;
                    }
                }
                unset($item);

                $this->syncEresepRacikanJson();
            });

            $this->isianRacikan = $isianLayar;
            $this->dispatch('toast', type: 'success', message: 'Obat racikan diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | DOSIS UNTUK — berlaku satu nomor racikan
     =============================== */
    #[Authorize('rj.emr.tulisEresep')]
    public function ubahPembagianDosis(int $urutanBahan, string $pembagianDosis): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $noRacikan = (string) ($this->eresepRacikan[$urutanBahan]['noRacikan'] ?? '');
        if ($noRacikan === '' || !isset(RacikanOptions::PEMBAGIAN_DOSIS[$pembagianDosis])) {
            return;
        }

        try {
            DB::transaction(function () use ($noRacikan, $pembagianDosis) {
                $this->lockRJRow($this->rjNo);

                $this->eresepRacikan = RacikanOptions::pasangPembagian($this->eresepRacikan, $noRacikan, $pembagianDosis);
                $this->simpanRacikanKeTabel($noRacikan);

                $this->syncEresepRacikanJson();
            });

            $this->afterSave("Dosis racikan {$noRacikan} diperbarui.");
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | JML / BENTUK / SIGNA — satu isian per nomor racikan. Tersimpan sendiri saat isiannya berubah,
     | jadi TANPA incrementVersion & tanpa memuat ulang isian: dokter sedang mengetik di kotak berikutnya.
     =============================== */
    #[Authorize('rj.emr.tulisEresep')]
    public function ubahNilaiRacikan(int $urutanBahan): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $noRacikan = (string) ($this->eresepRacikan[$urutanBahan]['noRacikan'] ?? '');
        if ($noRacikan === '') {
            return;
        }

        $isian = array_intersect_key($this->isianRacikan[$urutanBahan] ?? [], array_flip(['qty', 'catatan', 'catatanKhusus']));
        $isianTersimpan = array_intersect_key(RacikanOptions::isianList($this->eresepRacikan)[$urutanBahan], $isian);
        if (count($isian) < 3 || array_map(fn($nilai) => trim((string) $nilai), $isian) === $isianTersimpan) {
            return;
        }
        // Jml diketik lebih dulu, Bentuk belum dipilih: ditunggu, keterangannya tampil di bawah isian.
        if (filled($isian['qty']) && blank($isian['catatan']) && blank($isianTersimpan['catatan'])) {
            return;
        }

        $bentukLama = RacikanOptions::nilaiRacikan($this->eresepRacikan, $noRacikan)['catatan'];
        $validator = validator($isian, RacikanOptions::aturanRacikan('', $bentukLama), RacikanOptions::pesan(), RacikanOptions::namaIsian());

        if ($validator->fails()) {
            $this->dispatch('toast', type: 'error', message: $validator->errors()->first());
            return;
        }

        $nilaiRacikan = ['qty' => $isian['qty'], 'catatan' => $isian['catatan'], 'catatanKhusus' => $isian['catatanKhusus']];

        $isianLayar = $this->isianRacikan; // ketikan lain yang belum disimpan jangan tertimpa muat ulang dokumen

        try {
            DB::transaction(function () use ($noRacikan, $nilaiRacikan) {
                $this->lockRJRow($this->rjNo);

                $this->eresepRacikan = RacikanOptions::pasangNilaiRacikan($this->eresepRacikan, $noRacikan, $nilaiRacikan);
                $this->simpanRacikanKeTabel($noRacikan);

                $this->syncEresepRacikanJson();
            });

            $this->isianRacikan = $isianLayar;
            $this->dispatch('toast', type: 'success', message: "Racikan {$noRacikan} diperbarui.");
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /** Samakan baris tabel transaksi satu nomor racikan dengan daftar lokal. Dipanggil di dalam transaksi. */
    private function simpanRacikanKeTabel(string $noRacikan): void
    {
        foreach ($this->eresepRacikan as $bahan) {
            if ((string) ($bahan['noRacikan'] ?? '') !== $noRacikan) {
                continue;
            }
            DB::table('rstxn_rjobatracikans')
                ->where('rjobat_dtl', $bahan['rjObatDtl'])
                ->where('rj_no', $this->rjNo)
                ->update([
                    'dosis' => $bahan['dosis'] ?? null,
                    'qty' => ($bahan['qty'] ?? '') ?: null,
                    'catatan' => ($bahan['catatan'] ?? '') ?: null,
                    'catatan_khusus' => ($bahan['catatanKhusus'] ?? '') ?: null,
                ]);
        }
    }

    /* ===============================
     | REMOVE PRODUCT
     =============================== */
    #[Authorize('rj.emr.tulisEresep')]
    public function removeProduct(int $rjObatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($rjObatDtl) {
                // 1. Lock row dulu
                $this->lockRJRow($this->rjNo);

                // 2. Validasi keberadaan obat
                $obatExists = collect($this->eresepRacikan ?? [])->contains('rjObatDtl', $rjObatDtl);

                if (!$obatExists) {
                    throw new \RuntimeException("Obat racikan dengan ID {$rjObatDtl} tidak ditemukan.");
                }

                // 3. Hapus dari tabel transaksi
                DB::table('rstxn_rjobatracikans')->where('rjobat_dtl', $rjObatDtl)->where('rj_no', $this->rjNo)->delete();

                // 4. Hapus dari array lokal
                $urutanBahan = collect($this->eresepRacikan)->search(fn($bahan) => (string) ($bahan['rjObatDtl'] ?? '') === (string) $rjObatDtl);
                $noRacikan = (string) ($this->eresepRacikan[$urutanBahan]['noRacikan'] ?? '');
                $this->eresepRacikan = RacikanOptions::buangBahan($this->eresepRacikan, $urutanBahan);
                $this->simpanRacikanKeTabel($noRacikan);

                // 5. Sync JSON
                $this->syncEresepRacikanJson();
            });

            $this->afterSave('Obat racikan berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus obat racikan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET FORM ERESEP RACIKAN (draft)
     =============================== */
    public function resetFormEresepRacikan(): void
    {
        $this->reset('formEresepRacikan');
        $this->incrementVersion('eresep-racikan-rj');
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeModal(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->dispatch('close-modal', name: 'eresep-racikan-rj-actions');
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function afterSave(string $message): void
    {
        $this->muatIsianRacikan();
        $this->incrementVersion('eresep-racikan-rj');
        $this->dispatch('toast', type: 'success', message: $message);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->eresepRacikan = [];
        $this->dokumenTermuat = false;
        $this->formEresepRacikan = [];
        $this->noRacikan = 'R1';
        $this->isianRacikan = [];
    }
};
?>

<div>
    <div class="p-2 rounded-lg bg-surface-soft">
        <div class="px-4">

            {{-- CONTAINER UTAMA dengan wire:key --}}
            <div wire:key="{{ $this->renderKey('eresep-racikan-rj', [$rjNo ?? 'new']) }}">


                @can('rj.emr.tulisEresep')
                    <div x-data x-ref="racikanSection">

                        {{-- LOV + No Racikan --}}
                        @if (!$formEresepRacikan)
                            <div class="flex items-center gap-3 mt-2" x-init="$nextTick(() => $el.querySelector('input:not([disabled])')?.focus())">

                                <div class="flex-1">
                                    <livewire:lov.product.lov-product target="eresepRjObatRacikan" label="Nama Obat Racikan"
                                        :readonly="$isFormLocked" />
                                </div>

                                <div class="w-32">
                                    <x-input-label :value="__('No Racikan')" />
                                    <x-text-input wire:model="noRacikan" placeholder="R1" :disabled="$isFormLocked"
                                        class="mt-1" />
                                </div>
                            </div>
                        @endif

                        {{-- Form input obat racikan --}}
                        @if ($formEresepRacikan)
                            {{-- Jml, Bentuk & Signa satu per racikan: hanya diminta selama racikan ini belum punya (diubah di tabel).
                                 Semua sebaris, Nama Obat mengambil sisa lebar; turun baris sendiri hanya bila layar sempit. --}}
                            @php
                                $nilaiRacikan = \App\Support\Options\RacikanOptions::nilaiRacikan($eresepRacikan, (string) ($formEresepRacikan['noRacikan'] ?? ''));
                                $isiNilaiRacikan = implode('', $nilaiRacikan) === '';
                            @endphp
                            <div class="flex flex-wrap items-start gap-1 mt-2 mb-3">
                                <div class="w-14 shrink-0">
                                    <x-input-label value="Racikan" />
                                    <x-text-input class="w-full mt-1" wire:model.live.blur="formEresepRacikan.noRacikan" />
                                </div>
                                <div class="flex-1 min-w-[10rem]">
                                    <x-input-label value="Nama Obat" :required="true" />
                                    <x-text-input class="w-full mt-1" :disabled="true" wire:model="formEresepRacikan.productName" title="{{ $formEresepRacikan['productName'] ?? '' }}" />
                                    <x-input-error :messages="$errors->get('formEresepRacikan.productName')" class="mt-1" />
                                </div>
                                <div class="w-16 shrink-0">
                                    <x-input-label value="Dosis" :required="true" />
                                    <x-text-input class="w-full mt-1" :disabled="$isFormLocked" :error="$errors->has('formEresepRacikan.dosis')"
                                        wire:model="formEresepRacikan.dosis" x-ref="dosis" x-init="$nextTick(() => $el.focus())"
                                        x-on:keydown.enter.prevent="$refs.satuan.focus()" />
                                    <x-input-error :messages="$errors->get('formEresepRacikan.dosis')" class="mt-1" />
                                </div>
                                <div class="w-28 shrink-0">
                                    <x-input-label value="Satuan" :required="true" />
                                    <x-select-input class="mt-1" :disabled="$isFormLocked" :error="$errors->has('formEresepRacikan.takar')"
                                        wire:model="formEresepRacikan.takar" x-ref="satuan"
                                        x-on:keydown.enter.prevent="{{ $isiNilaiRacikan ? '$refs.qty.focus()' : '$wire.insertProduct()' }}">
                                        <option value="">-</option>
                                        @foreach (\App\Support\Options\RacikanOptions::SATUAN_DOSIS as $opsi)
                                            <option value="{{ $opsi }}">{{ $opsi }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('formEresepRacikan.takar')" class="mt-1" />
                                </div>
                                @if ($isiNilaiRacikan)
                                    <div class="w-16 shrink-0">
                                        <x-input-label value="Jml" />
                                        <x-text-input placeholder="Jml" class="w-full mt-1" :disabled="$isFormLocked" :error="$errors->has('formEresepRacikan.qty')"
                                            wire:model="formEresepRacikan.qty" x-ref="qty"
                                            x-on:keydown.enter.prevent="$refs.bentuk.focus()" />
                                        <x-input-error :messages="$errors->get('formEresepRacikan.qty')" class="mt-1" />
                                    </div>
                                    <div class="w-28 shrink-0">
                                        <x-input-label value="Bentuk" />
                                        <x-select-input class="mt-1" :disabled="$isFormLocked" :error="$errors->has('formEresepRacikan.catatan')"
                                            wire:model="formEresepRacikan.catatan" x-ref="bentuk"
                                            x-on:keydown.enter.prevent="$refs.signa.focus()">
                                            <option value="">-</option>
                                            @foreach (\App\Support\Options\RacikanOptions::BENTUK as $opsi)
                                                <option value="{{ $opsi }}">{{ $opsi }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('formEresepRacikan.catatan')" class="mt-1" />
                                    </div>
                                    <div class="w-32 shrink-0">
                                        <x-input-label value="Signa" />
                                        <x-text-input placeholder="Signa" class="w-full mt-1" :disabled="$isFormLocked" :error="$errors->has('formEresepRacikan.catatanKhusus')"
                                            wire:model="formEresepRacikan.catatanKhusus" x-ref="signa"
                                            x-on:keydown.enter.prevent="$wire.insertProduct()" />
                                        <x-input-error :messages="$errors->get('formEresepRacikan.catatanKhusus')" class="mt-1" />
                                    </div>
                                @endif
                                <div class="pt-6 shrink-0">
                                    <x-outline-button type="button"
                                        wire:click.prevent="resetFormEresepRacikan"
                                        wire:loading.attr="disabled"
                                        :disabled="$isFormLocked"
                                        class="!px-3 !text-red-600 !bg-red-50 !border-red-200 hover:!bg-red-100 hover:!text-red-700 hover:!border-red-300 dark:!text-red-400 dark:!bg-red-900/20 dark:!border-red-800/30 dark:hover:!bg-red-900/30 dark:hover:!text-red-300"
                                        title="Hapus draft">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                    </x-outline-button>
                                </div>
                            </div>
                        @endif

                    </div>
                @endcan

                <x-racikan-eresep.tabel-dokter :bahan-list="$eresepRacikan" :isian-racikan="$isianRacikan"
                    kunci-bahan="rjObatDtl" :terkunci="$isFormLocked" izin="rj.emr.tulisEresep" />

            </div>{{-- end wire:key wrapper --}}
        </div>
    </div>
</div>

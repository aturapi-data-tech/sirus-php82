<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Illuminate\Support\Facades\DB;
use App\Support\Options\RacikanOptions;
use Illuminate\Support\Str;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    public ?int $riHdrNo = null;
    public int $resepIndex = 0;
    /**
     * IRISAN dokumen: hanya cabang `eresepHdr` (daftar lembar resep RI).
     * Isian sel tabel lembar `$resepIndex` ada di `$isianRacikan`.
     */
    public array $eresepHdr = [];
    public array $formEresepRacikan = [];
    public string $noRacikan = 'R1';

    /** Isian sel tabel per baris — terpisah dari dokumen supaya ketikan yang belum di-Enter tidak ikut tersimpan saat obat lain disimpan. */
    public array $isianRacikan = [];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->eresepHdr = $data['eresepHdr'] ?? [];
        $this->muatIsianRacikan();
    }

    private function muatIsianRacikan(): void
    {
        $this->isianRacikan = RacikanOptions::isianList($this->eresepHdr[$this->resepIndex]['eresepRacikan'] ?? []);
    }
    protected array $renderAreas = ['eresep-racikan-ri'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas(['eresep-racikan-ri']);
        $this->findData($this->riHdrNo);
    }

    /* ===============================
     | FIND DATA
     =============================== */
    protected function findData(?int $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }

        if ($this->checkRIStatus($riHdrNo)) {
            $this->isFormLocked = true;
        }

        $data = $this->findDataRI($riHdrNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data rawat inap tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->eresepHdr[$this->resepIndex]['eresepRacikan'] ??= [];
    }

    /* ===============================
     | SYNC JSON (dipanggil dalam transaksi yang sudah punya lockRIRow)
     =============================== */
    private function syncJson(): void
    {
        $data = $this->findDataRI($this->riHdrNo) ?? [];
        if (empty($data)) {
            throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
        }

        // Patch hanya eresepRacikan di resepIndex ini
        $data['eresepHdr'][$this->resepIndex]['eresepRacikan'] = $this->eresepHdr[$this->resepIndex]['eresepRacikan'] ?? [];

        $this->updateJsonRI($this->riHdrNo, $data);
        $this->muatDariDokumen($data);
    }

    /* ===============================
     | LOV SELECTED
     =============================== */
    #[On('lov.selected.eresepRiObatRacikan')]
    public function onLovSelected(string $target, array $payload): void
    {
        $this->formEresepRacikan = [
            'productId' => $payload['product_id'],
            'productName' => $payload['product_name'],
            'jenisKeterangan' => 'Racikan',
            'noRacikan' => $this->noRacikan,
            'sedia' => 1,
            'dosis' => '', // angka dosis, mis. 5 atau 1/2
            'takar' => '', // satuan dosis: mg / g / ml / tablet / kapsul
            'qty' => '', // Jml racikan jadi, mis. 60
            'catatan' => '', // bentuk: Kapsul / Puyer / Salep / Sirup
            'catatanKhusus' => '', // signa
            'signaX' => 1,
            'signaHari' => 1,
            'productPrice' => (float) ($payload['sales_price'] ?? 0),
        ];

        $this->incrementVersion('eresep-racikan-ri');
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
    #[Authorize('ri.emr.tulisEresep')]
    public function insertProduct(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $this->formEresepRacikan = RacikanOptions::rapikanIsian($this->formEresepRacikan);
        $this->validate();

        $noRacikan = (string) $this->formEresepRacikan['noRacikan'];
        $pembagianDosis = RacikanOptions::pembagianRacikan($this->eresepHdr[$this->resepIndex]['eresepRacikan'] ?? [], $noRacikan) ?? 'perUnit';
        $teksDosis = RacikanOptions::teksDosis($this->formEresepRacikan['dosis'], $this->formEresepRacikan['takar'], $pembagianDosis);

        // Jml, bentuk & signa milik racikannya, bukan bahan ini: disimpan di bahan terakhir nomor racikan itu.
        $nilaiDiisi = array_filter([
            'qty' => trim((string) ($this->formEresepRacikan['qty'] ?? '')),
            'catatan' => trim((string) ($this->formEresepRacikan['catatan'] ?? '')),
            'catatanKhusus' => trim((string) ($this->formEresepRacikan['catatanKhusus'] ?? '')),
        ], fn($nilai) => $nilai !== '');

        try {
            DB::transaction(function () use ($noRacikan, $pembagianDosis, $teksDosis, $nilaiDiisi) {
                $this->lockRIRow($this->riHdrNo);

                $this->eresepHdr[$this->resepIndex]['eresepRacikan'][] = [
                    'noRacikan' => $this->formEresepRacikan['noRacikan'],
                    'productId' => $this->formEresepRacikan['productId'],
                    'productName' => $this->formEresepRacikan['productName'],
                    'jenisKeterangan' => 'Racikan',
                    'sedia' => $this->formEresepRacikan['sedia'],
                    'dosis' => $teksDosis, // angka + satuan, mis. "5 mg" / "3 tablet dibagi rata"
                    'pembagianDosis' => $pembagianDosis, // Dosis untuk: perUnit / dibagiRata (tidak ada di racikan lama)
                    'takar' => '', // dikosongkan: cetakan membacanya sebagai satuan hasil ("Jml Racikan 60 …")
                    'qty' => '', // Jml racikan; diisi susunNilaiRacikan() di bahan terakhir
                    'catatan' => '', // bentuk; idem
                    'catatanKhusus' => '', // signa; idem
                    'signaX' => $this->formEresepRacikan['signaX'],
                    'signaHari' => $this->formEresepRacikan['signaHari'],
                    'productPrice' => $this->formEresepRacikan['productPrice'] ?? 0,
                    'riObatDtl' => (string) Str::uuid(),
                    'riHdrNo' => $this->riHdrNo,
                    'resepIndex' => $this->resepIndex,
                ];

                $this->eresepHdr[$this->resepIndex]['eresepRacikan'] = RacikanOptions::susunNilaiRacikan($this->eresepHdr[$this->resepIndex]['eresepRacikan'], $noRacikan, $nilaiDiisi);

                $this->syncJson();
            });

            $this->reset('formEresepRacikan');
            $this->incrementVersion('eresep-racikan-ri');
            $this->dispatch('toast', type: 'success', message: 'Obat racikan berhasil ditambahkan.');
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UPDATE PRODUCT (inline edit)
     =============================== */
    #[Authorize('ri.emr.tulisEresep')]
    public function updateProduct(string $riObatDtl, ?string $dosis, ?string $takar): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $bahan = collect($this->eresepHdr[$this->resepIndex]['eresepRacikan'] ?? [])->first(fn($bahan) => (string) ($bahan['riObatDtl'] ?? '') === (string) $riObatDtl);
        if (!$bahan) {
            $this->dispatch('toast', type: 'error', message: 'Obat racikan tidak ditemukan.');
            return;
        }

        $noRacikan = (string) ($bahan['noRacikan'] ?? '');
        $pembagianDosis = RacikanOptions::pembagianRacikan($this->eresepHdr[$this->resepIndex]['eresepRacikan'], $noRacikan);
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
        $urutanBahan = collect($this->eresepHdr[$this->resepIndex]['eresepRacikan'])->search(fn($baris) => (string) ($baris['riObatDtl'] ?? '') === (string) $riObatDtl);
        $isianLayar = $this->isianRacikan;
        $isianLayar[$urutanBahan] = array_merge($isianLayar[$urutanBahan] ?? [], $isian);

        try {
            DB::transaction(function () use ($riObatDtl, $teksDosis, $pembagianDosis) {
                $this->lockRIRow($this->riHdrNo);

                foreach ($this->eresepHdr[$this->resepIndex]['eresepRacikan'] as &$item) {
                    if ((string) ($item['riObatDtl'] ?? '') === (string) $riObatDtl) {
                        $item['dosis'] = $teksDosis;
                        $item['pembagianDosis'] = $pembagianDosis;
                        $item['takar'] = '';
                        break;
                    }
                }
                unset($item);

                $this->syncJson();
            });

            $this->isianRacikan = $isianLayar;
            $this->dispatch('toast', type: 'success', message: 'Obat racikan diperbarui.');
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | DOSIS UNTUK — berlaku satu nomor racikan
     =============================== */
    #[Authorize('ri.emr.tulisEresep')]
    public function ubahPembagianDosis(int $urutanBahan, string $pembagianDosis): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $noRacikan = (string) ($this->eresepHdr[$this->resepIndex]['eresepRacikan'][$urutanBahan]['noRacikan'] ?? '');
        if ($noRacikan === '' || !isset(RacikanOptions::PEMBAGIAN_DOSIS[$pembagianDosis])) {
            return;
        }

        try {
            DB::transaction(function () use ($noRacikan, $pembagianDosis) {
                $this->lockRIRow($this->riHdrNo);

                $this->eresepHdr[$this->resepIndex]['eresepRacikan'] = RacikanOptions::pasangPembagian($this->eresepHdr[$this->resepIndex]['eresepRacikan'], $noRacikan, $pembagianDosis);

                $this->syncJson();
            });

            $this->incrementVersion('eresep-racikan-ri');
            $this->dispatch('toast', type: 'success', message: "Dosis racikan {$noRacikan} diperbarui.");
            $this->dispatch('eresep-ri.data-updated');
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
    #[Authorize('ri.emr.tulisEresep')]
    public function ubahNilaiRacikan(int $urutanBahan): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        $noRacikan = (string) ($this->eresepHdr[$this->resepIndex]['eresepRacikan'][$urutanBahan]['noRacikan'] ?? '');
        if ($noRacikan === '') {
            return;
        }

        $isian = array_intersect_key($this->isianRacikan[$urutanBahan] ?? [], array_flip(['qty', 'catatan', 'catatanKhusus']));
        $isianTersimpan = array_intersect_key(RacikanOptions::isianList($this->eresepHdr[$this->resepIndex]['eresepRacikan'])[$urutanBahan], $isian);
        if (count($isian) < 3 || array_map(fn($nilai) => trim((string) $nilai), $isian) === $isianTersimpan) {
            return;
        }
        // Jml diketik lebih dulu, Bentuk belum dipilih: ditunggu, keterangannya tampil di bawah isian.
        if (filled($isian['qty']) && blank($isian['catatan']) && blank($isianTersimpan['catatan'])) {
            return;
        }

        $bentukLama = RacikanOptions::nilaiRacikan($this->eresepHdr[$this->resepIndex]['eresepRacikan'], $noRacikan)['catatan'];
        $validator = validator($isian, RacikanOptions::aturanRacikan('', $bentukLama), RacikanOptions::pesan(), RacikanOptions::namaIsian());

        if ($validator->fails()) {
            $this->dispatch('toast', type: 'error', message: $validator->errors()->first());
            return;
        }

        $nilaiRacikan = ['qty' => $isian['qty'], 'catatan' => $isian['catatan'], 'catatanKhusus' => $isian['catatanKhusus']];

        $isianLayar = $this->isianRacikan; // ketikan lain yang belum disimpan jangan tertimpa muat ulang dokumen

        try {
            DB::transaction(function () use ($noRacikan, $nilaiRacikan) {
                $this->lockRIRow($this->riHdrNo);

                $this->eresepHdr[$this->resepIndex]['eresepRacikan'] = RacikanOptions::pasangNilaiRacikan($this->eresepHdr[$this->resepIndex]['eresepRacikan'], $noRacikan, $nilaiRacikan);

                $this->syncJson();
            });

            $this->isianRacikan = $isianLayar;
            $this->dispatch('toast', type: 'success', message: "Racikan {$noRacikan} diperbarui.");
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE PRODUCT
     =============================== */
    #[Authorize('ri.emr.tulisEresep')]
    public function removeProduct(string $riObatDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($riObatDtl) {
                $this->lockRIRow($this->riHdrNo);

                $obatExists = collect($this->eresepHdr[$this->resepIndex]['eresepRacikan'] ?? [])->contains('riObatDtl', $riObatDtl);

                if (!$obatExists) {
                    throw new \RuntimeException('Obat racikan tidak ditemukan.');
                }

                $urutanBahan = collect($this->eresepHdr[$this->resepIndex]['eresepRacikan'])->search(fn($bahan) => (string) ($bahan['riObatDtl'] ?? '') === (string) $riObatDtl);
                $this->eresepHdr[$this->resepIndex]['eresepRacikan'] = RacikanOptions::buangBahan($this->eresepHdr[$this->resepIndex]['eresepRacikan'], $urutanBahan);

                $this->syncJson();
            });

            $this->incrementVersion('eresep-racikan-ri');
            $this->dispatch('toast', type: 'success', message: 'Obat racikan berhasil dihapus.');
            $this->dispatch('eresep-ri.data-updated');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET FORM DRAFT
     =============================== */
    public function resetFormEresepRacikan(): void
    {
        $this->reset('formEresepRacikan');
        $this->incrementVersion('eresep-racikan-ri');
    }

    /* ===============================
     | HELPERS
     =============================== */
    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->eresepHdr = [];
        $this->formEresepRacikan = [];
        $this->noRacikan = 'R1';
        $this->isianRacikan = [];
    }
};
?>

<div>
    <div class="p-2 rounded-lg bg-surface-soft">
        <div class="px-4">
            <div wire:key="{{ $this->renderKey('eresep-racikan-ri', [$riHdrNo ?? 'new', $resepIndex]) }}">

                @php
                    $hasTTDResep = !empty(
                        $eresepHdr[$resepIndex]['tandaTanganDokter']['dokterPeresep'] ?? null
                    );
                    $isResepEditable = !$isFormLocked && !$hasTTDResep;
                @endphp

                @can('ri.emr.tulisEresep')
                    @if ($isResepEditable)
                        <div x-data>

                            {{-- LOV + No Racikan --}}
                            @if (!$formEresepRacikan)
                                <div class="flex items-center gap-3 mt-2" x-init="$nextTick(() => $el.querySelector('input:not([disabled])')?.focus())">
                                    <div class="flex-1">
                                        <livewire:lov.product.lov-product target="eresepRiObatRacikan"
                                            label="Nama Obat Racikan" :readonly="$isFormLocked" />
                                    </div>
                                    <div class="w-32">
                                        <x-input-label :value="__('No Racikan')" />
                                        <x-text-input wire:model="noRacikan" placeholder="R1" :disabled="$isFormLocked"
                                            class="mt-1" />
                                    </div>
                                </div>
                            @endif

                            {{-- Form Input --}}
                            @if ($formEresepRacikan)
                                {{-- Jml, Bentuk & Signa satu per racikan: hanya diminta selama racikan ini belum punya (diubah di tabel).
                                     Semua sebaris, Nama Obat mengambil sisa lebar; turun baris sendiri hanya bila layar sempit. --}}
                                @php
                                    $nilaiRacikan = \App\Support\Options\RacikanOptions::nilaiRacikan($eresepHdr[$resepIndex]['eresepRacikan'] ?? [], (string) ($formEresepRacikan['noRacikan'] ?? ''));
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
                    @endif
                @endcan

                <x-racikan-eresep.tabel-dokter :bahan-list="$eresepHdr[$resepIndex]['eresepRacikan'] ?? []" :isian-racikan="$isianRacikan"
                    kunci-bahan="riObatDtl" :terkunci="!$isResepEditable" izin="ri.emr.tulisEresep" />

            </div>{{-- end wire:key --}}
        </div>
    </div>
</div>

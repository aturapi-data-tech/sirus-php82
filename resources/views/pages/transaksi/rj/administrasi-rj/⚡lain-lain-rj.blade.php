<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-lainlain-rj'];

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    public array $rjLainLain = [];

    // Inline editing (tarif saja yang bisa diedit)
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $editingDtl = null;
    public array $editRow = [];

    public array $formEntryLainLain = [
        'lainLainId' => '',
        'lainLainDesc' => '',
        'lainLainPrice' => '',
    ];

    /* ===============================
     | LISTENER — sync lock saat parent broadcast (post/batal transaksi)
     =============================== */
    #[On('rj.administrasi-selesai')]
    public function onAdministrasiSelesai(int $rjNo): void
    {
        // Re-check status DB — lock kalau completed, unlock kalau di-batal-kan.
        if ((int) ($this->rjNo ?? 0) === $rjNo) {
            $this->isFormLocked = $this->checkRJStatus($this->rjNo);
        }
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);

        if ($this->rjNo) {
            $this->findData($this->rjNo);
            $this->isFormLocked = $this->checkRJStatus($this->rjNo);
        }
    }

    /* ===============================
     | FIND DATA
     =============================== */
    private function findData(int $rjNo): void
    {
        $this->rjLainLain = DB::table('rstxn_rjothers')
            ->join('rsmst_others', 'rsmst_others.other_id', 'rstxn_rjothers.other_id')
            ->select('rstxn_rjothers.rjo_dtl', 'rstxn_rjothers.other_id', 'rsmst_others.other_desc', 'rstxn_rjothers.other_price')
            ->where('rstxn_rjothers.rj_no', $rjNo)
            ->orderBy('rstxn_rjothers.rjo_dtl')
            ->get()
            ->map(
                fn($r) => [
                    'rjotherDtl' => (int) $r->rjo_dtl,
                    'lainLainId' => $r->other_id,
                    'lainLainDesc' => $r->other_desc,
                    'lainLainPrice' => $r->other_price,
                ],
            )
            ->toArray();
    }

    /* ===============================
     | REFRESH — event dari parent
     =============================== */
    #[On('administrasi-lain-lain-rj.updated')]
    public function onAdministrasiUpdated(): void
    {
        if ($this->rjNo) {
            $this->findData($this->rjNo);
        }
    }

    /* ===============================
     | LOV SELECTED — LAIN LAIN
     =============================== */
    #[On('lov.selected.lain-lain-rj')]
    public function onLainLainSelected(?array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        if (!$payload) {
            $this->formEntryLainLain['lainLainId'] = '';
            $this->formEntryLainLain['lainLainDesc'] = '';
            $this->formEntryLainLain['lainLainPrice'] = '';
            return;
        }

        $this->formEntryLainLain['lainLainId'] = $payload['other_id'];
        $this->formEntryLainLain['lainLainDesc'] = $payload['other_desc'];
        $this->formEntryLainLain['lainLainPrice'] = $payload['other_price'];

        $this->dispatch('focus-input-tarif-lainlain');
    }

    protected function rules(): array
    {
        return [
            'formEntryLainLain.lainLainId' => 'bail|required|exists:rsmst_others,other_id',
            'formEntryLainLain.lainLainDesc' => 'bail|required',
            'formEntryLainLain.lainLainPrice' => 'bail|required|numeric|min:0',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryLainLain.lainLainId.required' => ':attribute wajib dipilih.',
            'formEntryLainLain.lainLainId.exists' => ':attribute tidak valid.',
            'formEntryLainLain.lainLainDesc.required' => ':attribute wajib diisi.',
            'formEntryLainLain.lainLainPrice.required' => ':attribute wajib diisi.',
            'formEntryLainLain.lainLainPrice.numeric' => ':attribute harus berupa angka.',
            'formEntryLainLain.lainLainPrice.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryLainLain.lainLainPrice' => 'Tarif',
            'formEntryLainLain.lainLainId' => 'Lain-lain',
            'formEntryLainLain.lainLainDesc' => 'Deskripsi',
        ];
    }

    /* ===============================
     | INSERT LAIN-LAIN
     =============================== */
    public function insertLainLain(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        $this->validate();

        try {
            DB::transaction(function () {
                // Lock row RJ — cegah race condition sequence rjo_dtl
                $this->lockRJRow($this->rjNo);

                $last = DB::table('rstxn_rjothers')->select(DB::raw('nvl(max(rjo_dtl)+1,1) as rjo_dtl_max'))->first();

                DB::table('rstxn_rjothers')->insert([
                    'rjo_dtl' => $last->rjo_dtl_max,
                    'rj_no' => $this->rjNo,
                    'other_id' => $this->formEntryLainLain['lainLainId'],
                    'other_price' => $this->formEntryLainLain['lainLainPrice'],
                ]);

                $this->rjLainLain[] = [
                    'rjotherDtl' => (int) $last->rjo_dtl_max,
                    'lainLainId' => $this->formEntryLainLain['lainLainId'],
                    'lainLainDesc' => $this->formEntryLainLain['lainLainDesc'],
                    'lainLainPrice' => $this->formEntryLainLain['lainLainPrice'],
                ];

                $this->appendAdminLogRJ($this->rjNo, 'Tambah Lain-Lain: ' . $this->formEntryLainLain['lainLainDesc']);
            });

            $this->resetFormEntry();
            $this->dispatch('focus-lov-lainlain-rj');
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Lain-lain berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | INLINE EDIT — START / CANCEL
     =============================== */
    public function startEdit(int $rjotherDtl): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $row = collect($this->rjLainLain)->firstWhere('rjotherDtl', $rjotherDtl);
        if (!$row) {
            return;
        }

        $this->editingDtl = $rjotherDtl;
        $this->editRow = ['lainLainPrice' => $row['lainLainPrice']];
    }

    public function cancelEdit(): void
    {
        $this->editingDtl = null;
        $this->editRow = [];
        $this->resetValidation();
    }

    /* ===============================
     | INLINE EDIT — SAVE
     =============================== */
    public function saveEdit(): void
    {
        if ($this->isFormLocked || !$this->editingDtl) {
            return;
        }

        $this->validate(
            ['editRow.lainLainPrice' => 'bail|required|numeric|min:0'],
            [
                'editRow.lainLainPrice.required' => ':attribute wajib diisi.',
                'editRow.lainLainPrice.numeric' => ':attribute harus berupa angka.',
                'editRow.lainLainPrice.min' => ':attribute minimal :min.',
            ],
            [
                'editRow.lainLainPrice' => 'Tarif',
            ],
        );

        try {
            DB::transaction(function () {
                // Lock row RJ — update + array lokal harus atomik
                $this->lockRJRow($this->rjNo);

                DB::table('rstxn_rjothers')
                    ->where('rjo_dtl', $this->editingDtl)
                    ->where('rj_no', $this->rjNo)
                    ->update(['other_price' => $this->editRow['lainLainPrice']]);

                $this->rjLainLain = collect($this->rjLainLain)
                    ->map(function ($item) {
                        if ($item['rjotherDtl'] !== $this->editingDtl) {
                            return $item;
                        }
                        return array_merge($item, ['lainLainPrice' => $this->editRow['lainLainPrice']]);
                    })
                    ->toArray();

                $this->appendAdminLogRJ($this->rjNo, 'Edit Lain-Lain #' . $this->editingDtl . ' tarif jadi ' . $this->editRow['lainLainPrice']);
            });

            $this->editingDtl = null;
            $this->editRow = [];
            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Lain-lain berhasil diperbarui.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | REMOVE LAIN-LAIN
     =============================== */
    public function removeLainLain(int $rjotherDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, transaksi terkunci.');
            return;
        }

        try {
            DB::transaction(function () use ($rjotherDtl) {
                // Lock row RJ dulu
                $this->lockRJRow($this->rjNo);

                DB::table('rstxn_rjothers')->where('rjo_dtl', $rjotherDtl)->where('rj_no', $this->rjNo)->delete();

                $this->rjLainLain = collect($this->rjLainLain)->where('rjotherDtl', '!=', $rjotherDtl)->values()->toArray();

                $this->appendAdminLogRJ($this->rjNo, 'Hapus Lain-Lain #' . $rjotherDtl);
            });

            if ($this->editingDtl === $rjotherDtl) {
                $this->cancelEdit();
            }

            $this->dispatch('administrasi-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Lain-lain berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | RESET FORM ENTRY
     =============================== */
    public function resetFormEntry(): void
    {
        $this->reset(['formEntryLainLain']);
        $this->resetValidation();
        $this->incrementVersion('modal-lainlain-rj');
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-lainlain-rj', [$rjNo ?? 'new']) }}">

    {{-- LOCKED BANNER --}}
    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium text-amber-700 bg-amber-50 border border-amber-200 rounded-xl dark:bg-amber-900/20 dark:border-amber-600 dark:text-amber-300">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
            </svg>
            Pasien sudah pulang — data lain-lain terkunci, tidak dapat diubah.
        </div>
    @endif

    {{-- Kiri: form entri · Kanan: daftar data --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 items-start">
        {{-- FORM INPUT --}}
        <div class="p-4 border border-hairline rounded-2xl dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40" x-data
            x-on:focus-lov-lainlain-rj.window="$nextTick(() => {
                const fokus = () => {
                    const el = $refs.lovLainLainRj?.querySelector('input');
                    if (!el || el === document.activeElement) return;
                    if (document.activeElement?.matches('input, select, textarea')) return;
                    el.focus();
                };
                fokus();
                setTimeout(fokus, 150);
            })"
            x-on:focus-input-tarif-lainlain.window="$nextTick(() => $refs.inputTarifLainLain?.focus())">

            @if ($isFormLocked)
                <p class="text-sm italic text-muted-soft dark:text-gray-600">Form input dinonaktifkan.</p>
            @elseif (empty($formEntryLainLain['lainLainId']))
                {{-- Enter saat kolom cari masih kosong = selesai di tab ini → lompat ke Kasir. --}}
                <div x-ref="lovLainLainRj"
                    x-on:keydown.enter="if (!$event.target.value?.trim()) $dispatch('administrasi-rj-goto-tab', { tab: 'Kasir', focus: 'focus-input-diskon' })">
                    <livewire:lov.lain-lain.lov-lain-lain target="lain-lain-rj" label="Cari Lain-lain"
                        placeholder="Ketik kode/nama lain-lain..."
                        wire:key="lov-lainlain-rj-{{ $rjNo }}-{{ $renderVersions['modal-lainlain-rj'] ?? 0 }}" />
                </div>
            @else
                <div class="flex flex-wrap items-start gap-3">
                    {{-- Kode --}}
                    <div class="w-28">
                        <x-input-label value="Kode" class="mb-1" />
                        <x-text-input wire:model="formEntryLainLain.lainLainId" :error="$errors->has('formEntryLainLain.lainLainId')" disabled class="w-full text-sm" />
                    </div>

                    {{-- Deskripsi --}}
                    <div class="flex-1">
                        <x-input-label value="Lain-lain" class="mb-1" />
                        <x-text-input wire:model="formEntryLainLain.lainLainDesc" :error="$errors->has('formEntryLainLain.lainLainDesc')" disabled class="w-full text-sm" />
                        @error('formEntryLainLain.lainLainId')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                        <x-input-error :messages="$errors->get('formEntryLainLain.lainLainDesc')" class="mt-1" />
                    </div>

                    {{-- Tarif --}}
                    <div class="w-44" x-data
                        x-init="$nextTick(() => { $refs.inputTarifLainLain?.focus(); $refs.inputTarifLainLain?.select(); })">
                        <x-input-label value="Tarif" class="mb-1" />
                        <x-text-input-number wire:model="formEntryLainLain.lainLainPrice" :error="$errors->has('formEntryLainLain.lainLainPrice')" placeholder="Tarif"
                            class="text-sm" x-ref="inputTarifLainLain"
                            x-on:keydown.enter.prevent="$el.blur(); $wire.insertLainLain()" />
                        @error('formEntryLainLain.lainLainPrice')
                            <x-input-error :messages="$message" class="mt-1" />
                        @enderror
                    </div>

                    {{-- Tombol --}}
                    <div class="flex items-center gap-2 pt-6">
                        <x-icon-button color="gray" type="button" wire:click.prevent="resetFormEntry"
                            title="Batal — kosongkan form entri">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </x-icon-button>
                    </div>
                </div>
                {{-- Petunjuk cara simpan — tombol Tambah sudah ditiadakan --}}
                <p class="mt-3 text-xs text-muted dark:text-gray-400">
                    Tekan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>
                    di kolom terakhir untuk menyimpan.
                </p>
            @endif
        </div>

        {{-- TABEL DATA --}}
        <div class="overflow-hidden bg-canvas border border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead
                        class="text-sm font-semibold tracking-wide text-left text-gray-600 uppercase dark:text-gray-300 bg-surface-soft dark:bg-gray-800/50">
                        <tr>
                            <th class="px-4 py-3">Kode</th>
                            <th class="px-4 py-3">Keterangan</th>
                            <th class="px-4 py-3 text-right">Tarif</th>
                            @if (!$isFormLocked)
                                <th class="px-4 py-3 text-center w-28">Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                        @forelse ($rjLainLain as $item)
                            @php $isEditing = $editingDtl === $item['rjotherDtl']; @endphp
                            <tr wire:key="lainlain-row-{{ $item['rjotherDtl'] }}-{{ $isEditing ? 'edit' : 'view' }}" x-data
                                class="{{ $isEditing ? 'bg-blue-50 dark:bg-blue-900/20' : 'hover:bg-surface-soft dark:hover:bg-gray-800/40' }} transition">

                                {{-- Kode --}}
                                <td class="px-4 py-1.5 font-mono text-sm text-muted dark:text-gray-400 whitespace-nowrap">
                                    {{ $item['lainLainId'] }}
                                </td>

                                {{-- Deskripsi --}}
                                <td class="px-4 py-1.5 text-ink dark:text-gray-200 whitespace-nowrap">
                                    {{ $item['lainLainDesc'] }}
                                </td>

                                {{-- Tarif --}}
                                <td class="px-4 py-1.5 whitespace-nowrap">
                                    @if ($isEditing)                                    <div class="flex justify-end" x-data
                                            x-init="$nextTick(() => { $refs.editLainLainPrice?.focus(); $refs.editLainLainPrice?.select(); })">
                                            <x-text-input-number wire:model="editRow.lainLainPrice"
                                                placeholder="Tarif" class="text-sm w-44" x-ref="editLainLainPrice"
                                                x-on:keydown.enter.prevent="$el.blur(); $wire.saveEdit()" />
                                        </div>
                                        @error('editRow.lainLainPrice')
                                            <x-input-error :messages="$message" class="mt-1 text-right" />
                                        @enderror
                                    @else
                                        <span class="block font-semibold text-right text-ink dark:text-gray-200">
                                            Rp {{ number_format($item['lainLainPrice']) }}
                                        </span>
                                    @endif
                                </td>

                                {{-- Aksi --}}
                                @if (!$isFormLocked)
                                    <td class="px-4 py-1.5 whitespace-nowrap">
                                        @if ($isEditing)
                                            <div class="flex items-center justify-center gap-1">
                                                <x-primary-button type="button" wire:click="saveEdit"
                                                    wire:loading.attr="disabled" wire:target="saveEdit"
                                                    class="!px-3 !py-1 !text-xs">
                                                    <span wire:loading.remove wire:target="saveEdit" class="inline-flex items-center gap-2"><x-ikon nama="simpan" ukuran="w-3.5 h-3.5" /> Simpan</span>
                                                    <span wire:loading wire:target="saveEdit"><x-loading class="w-3 h-3" /></span>
                                                </x-primary-button>
                                                <x-secondary-button type="button" wire:click="cancelEdit"
                                                    class="px-3 py-1 text-xs">
                                                    <x-ikon nama="batal" ukuran="w-3.5 h-3.5" />
                                                    Batal
                                                </x-secondary-button>
                                            </div>
                                        @else
                                            <div class="flex items-center justify-center gap-1">
                                                <x-secondary-button type="button"
                                                    wire:click="startEdit({{ $item['rjotherDtl'] }})"
                                                    class="px-3 py-1 text-xs">
                                                    <x-ikon nama="ubah" ukuran="w-3.5 h-3.5" />
                                                    Edit
                                                </x-secondary-button>
                                                <x-hapus-button action="removeLainLain({{ $item['rjotherDtl'] }})" title="Hapus Lain-lain" message="Lain-lain ini akan dihapus. Lanjutkan?" />
                                            </div>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $isFormLocked ? 3 : 4 }}"
                                    class="px-4 py-10 text-sm text-center text-muted-soft dark:text-gray-600">
                                    <svg class="w-8 h-8 mx-auto mb-2 opacity-40" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                            d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                    </svg>
                                    Belum ada data lain-lain
                                </td>
                            </tr>
                        @endforelse
                    </tbody>

                    @if (!empty($rjLainLain))
                        <tfoot class="border-t border-hairline bg-surface-soft dark:bg-gray-800/50 dark:border-gray-700">
                            <tr>
                                <td colspan="{{ $isFormLocked ? 2 : 3 }}"
                                    class="px-4 py-3 text-sm font-semibold text-muted dark:text-gray-400">Total</td>
                                <td class="px-4 py-3 text-sm font-bold text-right text-ink dark:text-white">
                                    Rp {{ number_format(collect($rjLainLain)->sum('lainLainPrice')) }}
                                </td>
                                @if (!$isFormLocked)
                                    <td></td>
                                @endif
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>

</div>

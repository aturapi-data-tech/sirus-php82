<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['form-tambah-luar'];

    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $checkupNo = '';
    #[Reactive]
    public string $labStatus = 'P';
    public array $outDtlRows = [];
    public array $formOutDtl = [
        'laboutDesc' => '',
        'laboutPrice' => '',
        'laboutResult' => '',
        'laboutNormal' => '',
    ];

    /* =======================
     | Mount
     * ======================= */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        if ($this->checkupNo) {
            $this->loadOutDtlRows();
        }
    }

    /* =======================
     | Refresh from parent
     * ======================= */
    #[On('pemeriksaan-luar.refresh')]
    public function onRefresh(string $checkupNo = ''): void
    {
        if ($checkupNo) {
            $this->checkupNo = $checkupNo;
        }
        $this->loadOutDtlRows();
    }

    /* =======================
     | LOAD OUT DTL ROWS
     * ======================= */
    private function loadOutDtlRows(): void
    {
        $rows = DB::table('lbtxn_checkupoutdtls')
            ->select('labout_dtl', 'labout_desc', 'labout_price', 'labout_result', 'labout_normal')
            ->where('checkup_no', $this->checkupNo)
            ->orderBy('labout_dtl', 'asc')
            ->get();

        $this->outDtlRows = $rows->map(fn($r) => (array) $r)->toArray();
    }

    protected function rules(): array
    {
        return [
            'formOutDtl.laboutDesc' => 'required|string|max:1000',
            'formOutDtl.laboutPrice' => 'nullable|numeric|min:0',
        ];
    }

    protected function messages(): array
    {
        return [
            'formOutDtl.laboutDesc.required' => ':attribute wajib diisi.',
            'formOutDtl.laboutDesc.max' => ':attribute maksimal :max karakter.',
            'formOutDtl.laboutPrice.numeric' => ':attribute harus berupa angka.',
            'formOutDtl.laboutPrice.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formOutDtl.laboutDesc' => 'Deskripsi pemeriksaan',
            'formOutDtl.laboutPrice' => 'Tarif',
        ];
    }

    /* =======================
     | ADD OUT DTL
     * ======================= */
    public function addOutDtl(): void
    {
        Gate::authorize('penunjang.laborat.ubah');

        if ($this->labStatus !== 'P') {
            $this->dispatch('toast', type: 'warning', message: $this->labStatus === 'C' ? 'Sedang proses input hasil, tidak bisa menambah item.' : 'Hasil sudah disimpan.');
            return;
        }

        // Saat P hanya insert item (desc), hasil diisi nanti saat C

        $this->validate();

        try {
            $dtlNo = DB::scalar('SELECT NVL(TO_NUMBER(MAX(labout_dtl)) + 1, 1) FROM lbtxn_checkupoutdtls');

            DB::table('lbtxn_checkupoutdtls')->insert([
                'checkup_no' => $this->checkupNo,
                'labout_dtl' => $dtlNo,
                'labout_desc' => $this->formOutDtl['laboutDesc'],
                'labout_price' => $this->formOutDtl['laboutPrice'] !== '' ? $this->formOutDtl['laboutPrice'] : null,
                'labout_result' => $this->formOutDtl['laboutResult'] ?: null,
                'labout_normal' => $this->formOutDtl['laboutNormal'] ?: null,
            ]);

            $this->resetOutDtlForm();
            $this->loadOutDtlRows();
            $this->incrementVersion('form-tambah-luar');
            $this->dispatch('lab-tab.updated');
            $this->dispatch('focus-labout-desc');
            $this->dispatch('toast', type: 'success', message: 'Item pemeriksaan luar berhasil ditambahkan.');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menambah: ' . $e->getMessage());
        }
    }

    /* =======================
     | UPDATE OUT DTL FIELD
     * ======================= */
    public function updateOutDtlResult(int $laboutDtl, string $field, string $value): void
    {
        Gate::authorize('penunjang.laborat.ubah');

        // P = hanya desc, C = hanya hasil & normal, H = terkunci
        if ($this->labStatus === 'H') {
            $this->dispatch('toast', type: 'warning', message: 'Hasil LAB sudah disimpan, tidak bisa diubah.');
            return;
        }

        $allowed = $this->labStatus === 'P'
            ? ['labout_desc', 'labout_price']
            : ['labout_result', 'labout_normal'];
        if (!in_array($field, $allowed)) {
            return;
        }

        // labout_price: terima angka atau kosong → null
        $payload = $value;
        if ($field === 'labout_price') {
            $payload = $value !== '' ? (float) $value : null;
        }

        DB::table('lbtxn_checkupoutdtls')
            ->where('checkup_no', $this->checkupNo)
            ->where('labout_dtl', $laboutDtl)
            ->update([$field => $payload]);

        $this->loadOutDtlRows();
        $this->dispatch('lab-tab.updated');
    }

    /* =======================
     | DELETE OUT DTL
     * ======================= */
    public function deleteOutDtlRow(int $laboutDtl): void
    {
        Gate::authorize('penunjang.laborat.ubah');

        if ($this->labStatus !== 'P') {
            $this->dispatch('toast', type: 'warning', message: 'Tidak bisa menghapus, pemeriksaan sudah diproses.');
            return;
        }

        DB::table('lbtxn_checkupoutdtls')
            ->where('checkup_no', $this->checkupNo)
            ->where('labout_dtl', $laboutDtl)
            ->delete();

        $this->loadOutDtlRows();
        $this->dispatch('lab-tab.updated');
        $this->dispatch('toast', type: 'success', message: 'Item berhasil dihapus.');
    }

    /* =======================
     | RESET FORM
     * ======================= */
    private function resetOutDtlForm(): void
    {
        $this->formOutDtl = [
            'laboutDesc' => '',
            'laboutPrice' => '',
            'laboutResult' => '',
            'laboutNormal' => '',
        ];
        $this->resetValidation();
    }
};
?>

<div>
    <div class="space-y-4">
        {{-- Hak ubah dari Role Control — tanpa hak, isian tampil sebagai teks --}}
        @php $bolehUbah = (bool) auth()->user()?->can('penunjang.laborat.ubah'); @endphp

        @if ($labStatus === 'P')
            <div class="p-3 text-sm border rounded-lg bg-blue-50 border-blue-200 text-blue-700">
                Status: <strong>Administrasi</strong> — Tambah/hapus item pemeriksaan luar. Klik "Proses Administrasi" untuk lanjut entry hasil.
            </div>
        @elseif ($labStatus === 'H')
            <div class="p-3 text-sm border rounded-lg bg-green-50 border-green-200 text-green-700">
                Status: <strong>Selesai</strong> — Hasil pemeriksaan luar sudah tersimpan dan terkunci.
            </div>
        @endif

        {{-- FORM ADD (hanya saat P, hanya deskripsi) --}}
        @if ($labStatus === 'P' && $bolehUbah)
        <div class="p-4 border rounded-lg bg-surface-soft dark:bg-gray-800 dark:border-gray-700"
            x-data
            x-on:focus-labout-desc.window="$nextTick(() => setTimeout(() => $refs.inputLaboutDesc?.focus(), 100))">
            <h4 class="mb-3 text-sm font-semibold text-body dark:text-gray-200">Tambah Pemeriksaan Luar</h4>
            <div class="flex items-end gap-3"
                wire:key="{{ $this->renderKey('form-tambah-luar') }}">
                <div class="flex-1">
                    <x-input-label value="Deskripsi Pemeriksaan" />
                    <x-text-input wire:model="formOutDtl.laboutDesc" class="w-full mt-1"
                        placeholder="Nama pemeriksaan..." x-ref="inputLaboutDesc"
                        x-on:keydown.enter.prevent="$refs.inputLaboutPrice?.focus()" />
                    @error('formOutDtl.laboutDesc')
                        <span class="text-xs text-red-500">{{ $message }}</span>
                    @enderror
                </div>
                <div class="w-40">
                    <x-input-label value="Tarif (Rp)" />
                    <x-text-input-number wire:model="formOutDtl.laboutPrice" class="mt-1"
                        :error="$errors->has('formOutDtl.laboutPrice')" x-ref="inputLaboutPrice"
                        x-on:keydown.enter.prevent="$el.blur(); $wire.addOutDtl()" />
                    @error('formOutDtl.laboutPrice')
                        <span class="text-xs text-red-500">{{ $message }}</span>
                    @enderror
                </div>
                <x-primary-button type="button" wire:click="addOutDtl" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="addOutDtl"
                        class="flex items-center gap-1.5">
                        <x-ikon nama="tambah" />
                        Tambah
                    </span>
                    <span wire:loading wire:target="addOutDtl" class="flex items-center gap-1.5">
                        <x-loading /> Menyimpan...
                    </span>
                </x-primary-button>
            </div>
        </div>
        @endif

        {{-- OUT DTL TABLE --}}
        <div class="overflow-x-auto border rounded-lg border-hairline dark:border-gray-700">
            <table class="min-w-full text-sm divide-y divide-hairline dark:divide-gray-700">
                <thead class="bg-surface-soft dark:bg-gray-800">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-medium text-muted">No</th>
                        <th class="px-3 py-2 text-left text-xs font-medium text-muted">Deskripsi</th>
                        <th class="px-3 py-2 text-right text-xs font-medium text-muted">Tarif</th>
                        <th class="px-3 py-2 text-left text-xs font-medium text-muted">Hasil</th>
                        <th class="px-3 py-2 text-left text-xs font-medium text-muted">Nilai Normal</th>
                        <th class="px-3 py-2 text-center text-xs font-medium text-muted">Aksi</th>
                    </tr>
                </thead>
                <tbody class="bg-canvas divide-y divide-hairline dark:bg-gray-900 dark:divide-gray-700">
                    @forelse ($outDtlRows as $idx => $out)
                        <tr wire:key="lab-luar-dtl-{{ $out['labout_dtl'] ?? $idx }}" class="hover:bg-surface-soft dark:hover:bg-gray-800">
                            <td class="px-3 py-2 text-muted">{{ $idx + 1 }}</td>
                            {{-- Deskripsi: editable saat P, read-only saat C/H --}}
                            <td class="px-3 py-2">
                                @if ($labStatus === 'P' && $bolehUbah)
                                    <x-text-input type="text" value="{{ $out['labout_desc'] ?? '' }}"
                                        wire:change="updateOutDtlResult({{ $out['labout_dtl'] }}, 'labout_desc', $event.target.value)"
                                        class="text-sm" />
                                @else
                                    <div class="font-medium text-ink dark:text-gray-100">{{ $out['labout_desc'] ?? '-' }}</div>
                                @endif
                            </td>
                            {{-- Tarif: editable saat P, read-only saat C/H. Auto-format thousands. --}}
                            <td class="px-3 py-2 text-right">
                                @if ($labStatus === 'P' && $bolehUbah)
                                    <x-text-input-number value="{{ $out['labout_price'] ?? '' }}"
                                        class="!w-32"
                                        extra-blur="$wire.updateOutDtlResult({{ $out['labout_dtl'] }}, 'labout_price', raw.toString())"
                                        x-on:keydown.enter.prevent="$el.blur()" />
                                @else
                                    <span class="text-body dark:text-gray-300">
                                        {{ isset($out['labout_price']) && $out['labout_price'] !== null ? 'Rp ' . number_format($out['labout_price']) : '-' }}
                                    </span>
                                @endif
                            </td>
                            {{-- Hasil: editable saat C, read-only saat P/H --}}
                            <td class="px-3 py-2">
                                @if ($labStatus === 'C' && $bolehUbah)
                                    <x-text-input type="text" value="{{ $out['labout_result'] ?? '' }}"
                                        wire:change="updateOutDtlResult({{ $out['labout_dtl'] }}, 'labout_result', $event.target.value)"
                                        class="!w-40 text-sm"
                                        placeholder="Hasil..." />
                                @else
                                    <span class="text-body dark:text-gray-300">{{ $out['labout_result'] ?? '-' }}</span>
                                @endif
                            </td>
                            {{-- Normal: editable saat C, read-only saat P/H --}}
                            <td class="px-3 py-2">
                                @if ($labStatus === 'C' && $bolehUbah)
                                    <x-text-input type="text" value="{{ $out['labout_normal'] ?? '' }}"
                                        wire:change="updateOutDtlResult({{ $out['labout_dtl'] }}, 'labout_normal', $event.target.value)"
                                        class="!w-40 text-sm"
                                        placeholder="Normal..." />
                                @else
                                    <span class="text-body dark:text-gray-300">{{ $out['labout_normal'] ?? '-' }}</span>
                                @endif
                            </td>
                            {{-- Aksi: hapus hanya saat P --}}
                            <td class="px-3 py-2 text-center">
                                @if ($labStatus === 'P' && $bolehUbah)
                                    <button type="button"
                                        wire:click="deleteOutDtlRow({{ $out['labout_dtl'] }})"
                                        wire:confirm="Yakin hapus item ini?"
                                        class="text-red-500 hover:text-red-700">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round"
                                                stroke-width="2"
                                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                        </svg>
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-3 py-8 text-center text-muted-soft">
                                Belum ada pemeriksaan luar
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

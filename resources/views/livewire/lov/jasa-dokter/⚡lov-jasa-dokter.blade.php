<?php
use Livewire\Component;
use Livewire\Attributes\Reactive;
use Illuminate\Support\Facades\DB;

new class extends Component {
    public string $target = 'default';
    public string $label = 'Cari Jasa Dokter';
    public string $placeholder = 'Ketik kode/nama jasa dokter...';

    public string $search = '';
    public array $options = [];
    public bool $isOpen = false;
    public int $selectedIndex = 0;

    public ?array $selected = null;

    #[Reactive]
    public ?string $initialAccdocId = null;

    public bool $disabled = false;

    public function mount(): void
    {
        if (!$this->initialAccdocId) {
            return;
        }
        $this->loadSelected($this->initialAccdocId);
    }

    public function updatedInitialAccdocId($value): void
    {
        $this->selected = null;
        $this->search = '';
        $this->options = [];
        $this->isOpen = false;

        if (empty($value)) {
            return;
        }
        $this->loadSelected($value);
    }

    protected function loadSelected(string $accdocId): void
    {
        $row = DB::table('rsmst_accdocs')->select('accdoc_id', 'accdoc_desc', 'accdoc_price', 'accdoc_price_bpjs')->where('accdoc_id', $accdocId)->first();

        if ($row) {
            $this->selected = [
                'accdoc_id' => (string) $row->accdoc_id,
                'accdoc_desc' => (string) ($row->accdoc_desc ?? ''),
                'accdoc_price' => (int) ($row->accdoc_price ?? 0),
                'accdoc_price_bpjs' => (int) ($row->accdoc_price_bpjs ?? 0),
            ];
        }
    }

    public function updatedSearch(): void
    {
        if ($this->selected !== null) {
            return;
        }

        $keyword = trim($this->search);

        if (mb_strlen($keyword) < 2) {
            $this->closeAndResetList();
            return;
        }

        // ── Exact match by accdoc_id ──
        if (ctype_alnum($keyword)) {
            $exact = DB::table('rsmst_accdocs')->select('accdoc_id', 'accdoc_desc', 'accdoc_price', 'accdoc_price_bpjs')->where('accdoc_id', $keyword)->whereRaw("NVL(active_status,'1') = '1'")->first();

            if ($exact) {
                $this->dispatchSelected([
                    'accdoc_id' => (string) $exact->accdoc_id,
                    'accdoc_desc' => (string) ($exact->accdoc_desc ?? ''),
                    'accdoc_price' => (int) ($exact->accdoc_price ?? 0),
                    'accdoc_price_bpjs' => (int) ($exact->accdoc_price_bpjs ?? 0),
                ]);
                return;
            }
        }

        // ── Partial search ──
        $upper = mb_strtoupper($keyword);

        $rows = DB::table('rsmst_accdocs')
            ->select('accdoc_id', 'accdoc_desc', 'accdoc_price', 'accdoc_price_bpjs')
            ->whereRaw("NVL(active_status,'1') = '1'")
            ->where(function ($q) use ($upper) {
                $q->where(DB::raw('upper(accdoc_desc)'), 'like', "%{$upper}%")->orWhere(DB::raw('upper(accdoc_id)'), 'like', "%{$upper}%");
            })
            ->orderBy('accdoc_desc')
            ->orderBy('accdoc_id')
            ->limit(50)
            ->get();

        $this->options = $rows
            ->map(
                fn($row) => [
                    'accdoc_id' => (string) $row->accdoc_id,
                    'accdoc_desc' => (string) ($row->accdoc_desc ?? ''),
                    'accdoc_price' => (int) ($row->accdoc_price ?? 0),
                    'accdoc_price_bpjs' => (int) ($row->accdoc_price_bpjs ?? 0),
                    'label' => $row->accdoc_desc ?: '-',
                    'hint' => 'Kode: ' . $row->accdoc_id . ' • Rp ' . number_format($row->accdoc_price ?? 0),
                ],
            )
            ->toArray();

        // Tetap terbuka walau kosong: pesan "tidak ditemukan" ada di dalam dropdown.
        $this->isOpen = true;
        $this->selectedIndex = 0;

        if (count($this->options) > 0) {
            $this->emitScroll();
        }
    }

    public function clearSelected(): void
    {
        if ($this->disabled) {
            return;
        }

        $this->selected = null;
        $this->resetLov();
        $this->dispatch('lov.selected.' . $this->target, target: $this->target, payload: null);
    }

    public function close(): void
    {
        $this->isOpen = false;
    }

    public function resetLov(): void
    {
        $this->reset(['search', 'options', 'isOpen', 'selectedIndex']);
    }

    public function selectNext(): void
    {
        if (!$this->isOpen || count($this->options) === 0) {
            return;
        }
        $this->selectedIndex = ($this->selectedIndex + 1) % count($this->options);
        $this->emitScroll();
    }

    public function selectPrevious(): void
    {
        if (!$this->isOpen || count($this->options) === 0) {
            return;
        }
        $this->selectedIndex--;
        if ($this->selectedIndex < 0) {
            $this->selectedIndex = count($this->options) - 1;
        }
        $this->emitScroll();
    }

    public function choose(int $index): void
    {
        if (!isset($this->options[$index])) {
            return;
        }

        $this->dispatchSelected([
            'accdoc_id' => $this->options[$index]['accdoc_id'] ?? '',
            'accdoc_desc' => $this->options[$index]['accdoc_desc'] ?? '',
            'accdoc_price' => $this->options[$index]['accdoc_price'] ?? 0,
            'accdoc_price_bpjs' => $this->options[$index]['accdoc_price_bpjs'] ?? 0,
        ]);
    }

    public function chooseHighlighted(): void
    {
        $this->choose($this->selectedIndex);
    }

    protected function closeAndResetList(): void
    {
        $this->options = [];
        $this->isOpen = false;
        $this->selectedIndex = 0;
    }

    protected function dispatchSelected(array $payload): void
    {
        $this->selected = $payload;
        $this->search = '';
        $this->options = [];
        $this->isOpen = false;
        $this->selectedIndex = 0;

        $this->dispatch('lov.selected.' . $this->target, target: $this->target, payload: $payload);
    }

    protected function emitScroll(): void
    {
        $this->dispatch('lov-scroll', id: $this->getId(), index: $this->selectedIndex);
    }
};
?>

<x-lov.dropdown :id="$this->getId()" :isOpen="$isOpen" :selectedIndex="$selectedIndex" close="close">
    <x-input-label :value="$label" />

    <div class="relative mt-1">
        @if ($selected === null)
            @if (!$disabled)
                <x-text-input type="text" class="block w-full" :placeholder="$placeholder" wire:model.live.debounce.250ms="search"
                    wire:keydown.escape.prevent="resetLov" wire:keydown.arrow-down.prevent="selectNext"
                    wire:keydown.arrow-up.prevent="selectPrevious" wire:keydown.enter.prevent="chooseHighlighted" />
            @else
                <x-text-input type="text" class="block w-full bg-gray-100 cursor-not-allowed dark:bg-gray-800"
                    :placeholder="$placeholder" disabled />
            @endif
        @else
            <div class="flex items-center gap-2">
                <div class="flex-1">
                    <x-text-input type="text" class="block w-full" :value="$selected['accdoc_id'] . ' — ' . $selected['accdoc_desc']" disabled />
                </div>
                @if (!$disabled)
                    <x-secondary-button type="button" wire:click="clearSelected" class="px-4 whitespace-nowrap">
                        <x-ikon nama="ubah" />
                        Ubah
                    </x-secondary-button>
                @endif
            </div>
        @endif

        {{-- Dropdown list --}}
        @if ($isOpen && $selected === null && !$disabled)
            <div wire:ignore.self x-anchor.fixed.bottom-start.offset.8="$el.parentElement" x-melayang.lebar.daftar
                class="z-50 overflow-hidden bg-white border border-gray-200 shadow-lg rounded-xl dark:bg-gray-900 dark:border-gray-700">
                <ul class="overflow-y-auto divide-y divide-gray-100 max-h-72 dark:divide-gray-800">
                    @foreach ($options as $index => $option)
                        <li wire:key="lov-jd-{{ $option['accdoc_id'] }}-{{ $index }}"
                            x-ref="lovItem{{ $index }}">
                            <x-lov.item wire:click="choose({{ $index }})" :active="$index === $selectedIndex">
                                <div class="font-semibold text-gray-900 dark:text-gray-100">
                                    {{ $option['label'] }}
                                </div>
                                @if (!empty($option['hint']))
                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ $option['hint'] }}
                                    </div>
                                @endif
                            </x-lov.item>
                        </li>
                    @endforeach
                </ul>

                @if (mb_strlen(trim($search)) >= 2 && count($options) === 0)
                    <div class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                        Data tidak ditemukan.
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-lov.dropdown>

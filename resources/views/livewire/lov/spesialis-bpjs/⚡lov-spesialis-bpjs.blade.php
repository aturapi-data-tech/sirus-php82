<?php
// resources/views/livewire/lov/spesialis-bpjs/lov-spesialis-bpjs.blade.php

use Livewire\Component;
use Livewire\Attributes\Reactive;
use App\Support\Options\SpesialisBpjsOptions;

/**
 * Pilihan spesialis BPJS untuk rujukan. Beda dari lov-poli: isinya daftar BPJS, bukan Master Poli,
 * jadi spesialis yang tidak dimiliki RS sendiri tetap bisa dipilih.
 */
new class extends Component {
    /** Target untuk membedakan LOV ini dipakai di form mana */
    public string $target = 'default';

    /** UI */
    public string $label = 'Cari Spesialis';
    public string $placeholder = 'Ketik kode atau nama spesialis...';

    /** State pencarian */
    public string $search = '';
    public array $options = [];
    public bool $isOpen = false;
    public int $selectedIndex = 0;

    /** Selected state */
    public ?array $selected = null;

    /** Kode yang sudah tersimpan di form induk. */
    #[Reactive]
    public ?string $initialKodeSpesialis = null;

    /** Jika true, input non-aktif dan tombol Ubah disembunyikan */
    public bool $disabled = false;

    public function mount(): void
    {
        $this->loadSelected($this->initialKodeSpesialis);
    }

    public function updatedInitialKodeSpesialis(?string $value): void
    {
        $this->resetLov();
        $this->loadSelected($value);
    }

    private function loadSelected(?string $kodeSpesialis): void
    {
        $kodeSpesialis = strtoupper(trim((string) $kodeSpesialis));
        // Kode di luar daftar (data lama) tetap ditampilkan apa adanya, supaya terlihat dan bisa diubah.
        $this->selected = $kodeSpesialis === '' ? null : [
            'kode_spesialis' => $kodeSpesialis,
            'nama_spesialis' => SpesialisBpjsOptions::nama($kodeSpesialis) ?? $kodeSpesialis,
        ];
    }

    public function updatedSearch(): void
    {
        if ($this->selected !== null) {
            return;
        }

        $this->selectedIndex = 0;
        $this->options = SpesialisBpjsOptions::cari($this->search);
        // Tetap terbuka walau kosong: pesan "tidak ditemukan" ada di dalam dropdown.
        $this->isOpen = trim($this->search) !== '';

        if (count($this->options) > 0) {
            $this->emitScroll();
        }
    }

    public function choose(int $index): void
    {
        if ($this->disabled || !isset($this->options[$index])) {
            return;
        }
        $payload = $this->options[$index];
        $this->resetLov();
        $this->selected = $payload;
        $this->dispatch('lov.selected.' . $this->target, target: $this->target, payload: $payload);
    }

    public function chooseHighlighted(): void
    {
        $this->choose($this->selectedIndex);
    }

    public function selectNext(): void
    {
        $this->pindahSorotan(1);
    }

    public function selectPrevious(): void
    {
        $this->pindahSorotan(-1);
    }

    private function pindahSorotan(int $langkah): void
    {
        $jumlah = count($this->options);
        if (!$this->isOpen || $jumlah === 0) {
            return;
        }
        $this->selectedIndex = ($this->selectedIndex + $langkah + $jumlah) % $jumlah;
        $this->emitScroll();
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

    private function emitScroll(): void
    {
        $this->dispatch('lov-scroll', id: $this->getId(), index: $this->selectedIndex);
    }
};
?>

<x-lov.dropdown :id="$this->getId()" :isOpen="$isOpen" :selectedIndex="$selectedIndex" close="close">

    <x-input-label :value="$label" />

    <div class="relative mt-1">

        @if ($selected === null)
            {{-- ── MODE CARI ── --}}
            @if (!$disabled)
                <x-text-input type="text" class="block w-full" :placeholder="$placeholder" wire:model.live.debounce.250ms="search"
                    wire:keydown.escape.prevent="resetLov" wire:keydown.arrow-down.prevent="selectNext"
                    wire:keydown.arrow-up.prevent="selectPrevious" wire:keydown.enter.prevent="chooseHighlighted" />
            @else
                <x-text-input type="text" class="block w-full bg-gray-100 cursor-not-allowed dark:bg-gray-800"
                    :placeholder="$placeholder" disabled />
            @endif
        @else
            {{-- ── MODE SELECTED ── --}}
            <div class="flex items-start gap-2">
                <div class="flex-1 min-w-0">
                    <x-text-input type="text" class="block w-full" :value="$selected['nama_spesialis']" disabled />
                </div>

                @if (!$disabled)
                    <x-secondary-button type="button" wire:click="clearSelected"
                        class="px-4 whitespace-nowrap shrink-0">
                        <x-ikon nama="ubah" />
                        Ubah
                    </x-secondary-button>
                @endif
            </div>
        @endif

        {{-- ── DROPDOWN LIST ── --}}
        @if ($isOpen && $selected === null && !$disabled)
            <div wire:ignore.self x-anchor.fixed.bottom-start.offset.8="$el.parentElement" x-melayang.lebar.daftar
                class="z-50 overflow-hidden bg-white border border-gray-200
                        shadow-lg rounded-xl dark:bg-gray-900 dark:border-gray-700">
                <ul class="overflow-y-auto divide-y divide-gray-100 max-h-72 dark:divide-gray-800">
                    @foreach ($options as $index => $option)
                        <li wire:key="lov-spesialis-bpjs-{{ $option['kode_spesialis'] }}-{{ $index }}"
                            x-ref="lovItem{{ $index }}">
                            <x-lov.item wire:click="choose({{ $index }})" :active="$index === $selectedIndex">
                                <div class="font-semibold text-gray-900 dark:text-gray-100">
                                    {{ $option['nama_spesialis'] }}
                                </div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                    Kode BPJS: {{ $option['kode_spesialis'] }}
                                </div>
                            </x-lov.item>
                        </li>
                    @endforeach
                </ul>

                @if (count($options) === 0)
                    <div class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                        Data tidak ditemukan.
                    </div>
                @endif
            </div>
        @endif

    </div>

</x-lov.dropdown>

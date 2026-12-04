<?php
// Bantuan → Tutorial: tutorial pengguna, isi dibaca dari docs/tutorial/NN-*.md (App\Support\Tutorial\Tutorial).
// Halaman baca saja — tanpa aksi tulis. Menambah bagian cukup menambah berkas .md di docs/tutorial.

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use App\Support\Tutorial\Tutorial;

new class extends Component {
    public string $bagian = '';

    /** Kata kunci pencarian cepat — ikut di URL (?cari=) agar daftar hasil tetap tampil setelah membuka satu hasil. */
    #[Url(as: 'cari', except: '')]
    public string $cari = '';

    public function mount(?string $bagian = null): void
    {
        // Tanpa slug → bagian pertama UNTUK PERAN user. Slug di luar peran tetap dibuka (tautan antar-bagian
        // seperti "lihat Master Dokter" tidak boleh mati) — hanya tidak tampil di daftar isi (Tutorial::PERAN).
        $daftar = $this->daftar;
        $this->bagian = Tutorial::ada($bagian) ? $bagian : (string) (array_key_first($daftar) ?? array_key_first(Tutorial::daftarUrutBelajar()));
    }

    /** slug => judul untuk peran user, urut sesi belajar (tombol sebelum/berikutnya ikut urutan ini). */
    #[Computed]
    public function daftar(): array
    {
        return Tutorial::daftarUrutBelajar(Tutorial::peranUser());
    }

    #[Computed]
    public function sesi(): array
    {
        return Tutorial::sesi(Tutorial::peranUser());
    }

    /**
     * Hasil pencarian cepat (bagian sesuai peran user). cuplikanHtml = cuplikan yang SETIAP potongannya sudah
     * di-escape e(), lalu kata kunci dibungkus <mark> — aman dicetak dengan {!! !!}.
     */
    #[Computed]
    public function hasilCari(): array
    {
        $kataList = Tutorial::kataKunci($this->cari);
        if ($kataList === []) {
            return [];
        }
        $pola = '/(?<![\\p{L}\\p{N}])(' . implode('|', array_map(fn ($kata) => preg_quote($kata, '/'), $kataList)) . ')/iu';

        return array_map(function ($temuan) use ($pola) {
            $cuplikanHtml = '';
            foreach (preg_split($pola, $temuan['cuplikan'], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $urutan => $potongan) {
                $cuplikanHtml .= $urutan % 2 === 1
                    ? '<mark class="px-0.5 rounded bg-brand-lime/40 text-ink dark:bg-brand-lime/30 dark:text-white">' . e($potongan) . '</mark>'
                    : e($potongan);
            }
            $temuan['cuplikanHtml'] = $cuplikanHtml;

            return $temuan;
        }, Tutorial::cari($this->cari, Tutorial::peranUser()));
    }

    #[Computed]
    public function isi(): ?array
    {
        return $this->bagian !== '' && Tutorial::ada($this->bagian) ? Tutorial::bagian($this->bagian) : null;
    }
};
?>

<div>
    <x-page-title title="Tutorial SIRUS"
        subtitle="Panduan memakai SIRUS langkah demi langkah — pelayanan & rekam medis RJ, UGD, rawat inap, penunjang" />

    @php
        $daftar = $this->daftar;
        $kunci = array_keys($daftar);
        $posisi = array_search($bagian, $kunci, true);
        $sebelum = $posisi !== false && $posisi > 0 ? $kunci[$posisi - 1] : null;
        $sesudah = $posisi !== false && $posisi < count($kunci) - 1 ? $kunci[$posisi + 1] : null;
        $isi = $this->isi;
    @endphp

    <div class="w-full min-h-[calc(100vh-5rem)] bg-white dark:bg-gray-800">
        <div class="px-6 pt-4 pb-16">
            @if ($daftar === [])
                <p class="text-sm text-gray-500">Belum ada tutorial. Tambahkan berkas <code>docs/tutorial/01-judul.md</code>.</p>
            @else
                <div class="grid grid-cols-1 gap-8 lg:grid-cols-[240px_1fr] xl:grid-cols-[240px_1fr_200px]">

                    {{-- Daftar bagian per SESI BELAJAR (Tutorial::SESI) — sesi yang memuat bagian aktif terbuka --}}
                    <aside class="self-start space-y-2 lg:sticky lg:top-24 lg:max-h-[calc(100vh-7rem)] lg:overflow-y-auto">
                        {{-- Pencarian cepat: tekan "/" dari mana saja untuk fokus, Esc untuk mengosongkan --}}
                        <div class="relative" x-data
                            x-on:keydown.window.slash="if (!['INPUT','TEXTAREA','SELECT'].includes($event.target.tagName) && !$event.target.isContentEditable) { $event.preventDefault(); $refs.kotakCari.focus() }">
                            <x-text-input x-ref="kotakCari" type="search" wire:model.live.debounce.300ms="cari"
                                x-on:keydown.escape="$wire.set('cari', '')"
                                placeholder="Cari tutorial… (tekan /)" class="w-full text-sm" />
                        </div>

                        @if (trim($cari) !== '')
                            @php $hasilCari = $this->hasilCari; @endphp
                            <div class="space-y-1" wire:loading.class="opacity-60" wire:target="cari">
                                @if (Tutorial::kataKunci($cari) === [])
                                    <p class="px-2 py-3 text-sm text-muted">Ketik minimal 2 huruf.</p>
                                @elseif ($hasilCari === [])
                                    <p class="px-2 py-3 text-sm text-muted">Tidak ada hasil untuk <span class="font-semibold text-ink dark:text-gray-200">{{ $cari }}</span>.</p>
                                @else
                                    <p class="px-2 text-xs text-muted">{{ count($hasilCari) }}{{ count($hasilCari) >= 30 ? '+' : '' }} hasil</p>
                                    @foreach ($hasilCari as $temuan)
                                        <a wire:key="hasil-cari-{{ $temuan['slug'] }}-{{ $temuan['anchor'] }}"
                                            href="{{ route('bantuan.tutorial', ['bagian' => $temuan['slug'], 'cari' => $cari]) }}{{ $temuan['anchor'] !== '' ? '#' . $temuan['anchor'] : '' }}"
                                            class="block px-2.5 py-2 rounded-lg border transition-colors
                                                {{ $temuan['slug'] === $bagian ? 'border-brand-green/40 bg-surface-soft dark:bg-gray-900' : 'border-transparent hover:bg-surface-soft dark:hover:bg-gray-700/50' }}">
                                            <span class="block text-[11px] text-muted dark:text-gray-400">
                                                <span class="font-mono">{{ (int) substr($temuan['slug'], 0, 2) }}.</span>
                                                {{ preg_replace('/^(Bagian\s+\d+:\s*|Mulai di Sini:\s*)/u', '', $temuan['judulBab']) }}
                                            </span>
                                            <span class="block text-sm font-semibold text-ink dark:text-gray-100">{{ $temuan['judulSeksi'] !== '' ? $temuan['judulSeksi'] : 'Pembuka' }}</span>
                                            <span class="mt-0.5 text-xs leading-snug text-body dark:text-gray-300 line-clamp-3">{!! $temuan['cuplikanHtml'] !!}</span>
                                        </a>
                                    @endforeach
                                @endif
                            </div>
                        @else
                        @foreach ($this->sesi as $s)
                            @php $sesiAktif = array_key_exists($bagian, $s['bagian']); @endphp
                            <div x-data="{ open: @js($sesiAktif) }" wire:key="tutorial-sesi-{{ $loop->index }}"
                                class="overflow-hidden border rounded-xl border-hairline dark:border-gray-700 {{ $sesiAktif ? 'bg-surface-soft dark:bg-gray-900' : '' }}">
                                <button type="button" @click="open = !open"
                                    class="flex items-start justify-between w-full gap-2 px-3 py-2 text-left hover:bg-surface-soft dark:hover:bg-gray-700/50">
                                    <span>
                                        <span class="block text-sm font-semibold text-ink dark:text-gray-100">{{ $s['judul'] }}</span>
                                        @if ($s['untuk'] !== '')
                                            <span class="block text-[11px] leading-tight text-muted dark:text-gray-400">{{ $s['untuk'] }}</span>
                                        @endif
                                    </span>
                                    <span class="flex items-center gap-1 mt-0.5 shrink-0 text-muted">
                                        <span class="text-[11px] font-mono">{{ count($s['bagian']) }}</span>
                                        <svg class="w-4 h-4 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </span>
                                </button>
                                <nav x-show="open" x-collapse class="px-1 pb-1.5 space-y-0.5">
                                    @foreach ($s['bagian'] as $slug => $judul)
                                        <a href="{{ route('bantuan.tutorial', $slug) }}" wire:navigate
                                            class="flex gap-2 px-2.5 py-1.5 text-sm rounded-lg transition-colors
                                                {{ $slug === $bagian
                                                    ? 'bg-canvas font-semibold text-ink shadow-sm dark:bg-gray-700 dark:text-white'
                                                    : 'text-body hover:bg-canvas dark:text-gray-300 dark:hover:bg-gray-700/50' }}">
                                            <span class="font-mono text-muted">{{ (int) substr($slug, 0, 2) }}.</span>
                                            <span>{{ preg_replace('/^(Bagian\s+\d+:\s*|Mulai di Sini:\s*)/u', '', $judul) }}</span>
                                        </a>
                                    @endforeach
                                </nav>
                            </div>
                        @endforeach
                        @endif
                    </aside>

                    {{-- Isi bagian --}}
                    <article class="min-w-0">
                        @if ($isi)
                            <h1 class="mb-4 text-2xl font-bold text-gray-900 dark:text-white">{{ $isi['judul'] }}</h1>
                            @if ($posisi === false)
                                <p class="px-3 py-2 mb-4 text-sm border rounded-lg text-body bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700 dark:text-gray-300">
                                    Bagian ini tidak ada di daftar tutorial untuk peran Anda; dibuka karena ditautkan dari bagian lain.
                                </p>
                            @endif
                            <div class="md-doc md-tutorial">{!! $isi['html'] !!}</div>

                            <div class="flex items-center justify-between gap-4 pt-6 mt-10 border-t border-gray-200 dark:border-gray-700">
                                @if ($sebelum)
                                    <a href="{{ route('bantuan.tutorial', $sebelum) }}" wire:navigate
                                        class="text-sm text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white">
                                        ← {{ $daftar[$sebelum] }}</a>
                                @else
                                    <span></span>
                                @endif
                                @if ($sesudah)
                                    <a href="{{ route('bantuan.tutorial', $sesudah) }}" wire:navigate
                                        class="text-sm font-semibold text-right text-brand-green hover:underline dark:text-brand-lime">
                                        {{ $daftar[$sesudah] }} →</a>
                                @endif
                            </div>
                        @endif
                    </article>

                    {{-- Di halaman ini --}}
                    @if ($isi && $isi['isi'] !== [])
                        <aside class="self-start hidden xl:block xl:sticky xl:top-24">
                            <div class="px-3 mb-1 text-xs font-semibold tracking-wide text-gray-400 uppercase dark:text-gray-500">Di halaman ini</div>
                            <nav class="space-y-0.5">
                                @foreach ($isi['isi'] as $id => $teks)
                                    <a href="#{{ $id }}" class="block px-3 py-1 text-xs text-gray-600 rounded hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-700/50">{{ $teks }}</a>
                                @endforeach
                            </nav>
                        </aside>
                    @endif
                </div>
            @endif
        </div>
    </div>
</div>

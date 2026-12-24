<?php
// resources/views/pages/components/rekam-medis/penunjang/pemeriksaan-alat-display/pemeriksaan-alat-display.blade.php
//
// Hasil Penunjang > Pemeriksaan Alat: riwayat USG/echo/EKG satu pasien lintas kunjungan RJ, UGD, RI (pola radiologi-display).
// Sumber: JSON kunjungan, kunci pemeriksaanAlat (App\Support\Pacs\PemeriksaanAlat::riwayatPasien).
// Aksi per entri: Cetak hasil bacaan (sudah TTD-E) dan Lihat Gambar (viewer OHIF).

use Livewire\Component;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Reactive;
use App\Support\Pacs\PemeriksaanAlat;

new class extends Component {
    #[Reactive]
    public string $regNo = '';

    public function mount($regNo = ''): void
    {
        $this->regNo = (string) $regNo;
    }

    #[Computed]
    public function riwayatList(): array
    {
        return PemeriksaanAlat::riwayatPasien($this->regNo);
    }

    /** Cetak dibaca ulang dari riwayat pasien yang sedang dibuka; nomor A… unik se-RS. */
    public function cetak(string $nomor)
    {
        if (!auth()->user()?->can('penunjang.lihatHasil')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang melihat hasil penunjang.');
            return;
        }
        $baris = collect(PemeriksaanAlat::riwayatPasien($this->regNo))
            ->first(fn($row) => ($row['entri']['nomor'] ?? '') === $nomor);
        if (!$baris || empty($baris['entri']['bacaan']['ttd'])) {
            $this->dispatch('toast', type: 'warning', message: 'Bacaan belum TTD-E, belum bisa dicetak.');
            return;
        }
        try {
            $pdf = PemeriksaanAlat::pdf($baris['entri'], $this->regNo, $baris['dokter']);
        } catch (\Throwable $exception) {
            report($exception);
            $this->dispatch('toast', type: 'error', message: 'Gagal mencetak: ' . $exception->getMessage());
            return;
        }

        return response()->streamDownload(fn() => print $pdf->output(), "hasil-{$nomor}-{$this->regNo}.pdf");
    }
};
?>

<div>
    <div class="w-full p-4 space-y-3 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">
        <div class="flex items-center gap-2 text-sm font-semibold uppercase text-body dark:text-gray-300">
            <span>Riwayat Pemeriksaan dengan Alat</span>
            @if (count($this->riwayatList) > 0)
                <span class="px-2 py-0.5 text-sm normal-case bg-blue-100 rounded-full text-brand">{{ count($this->riwayatList) }} Pemeriksaan</span>
            @endif
        </div>

        @forelse ($this->riwayatList as $row)
            @php
                $entri = $row['entri'];
                $gambar = $entri['gambar'] ?? null;
                $ttd = $entri['bacaan']['ttd'] ?? null;
            @endphp
            <div class="p-4 border rounded-xl border-hairline dark:border-gray-700" wire:key="riwayat-alat-{{ $entri['nomor'] }}">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono text-lg font-bold text-ink dark:text-gray-100">{{ $entri['nomor'] }}</span>
                            <span class="text-base font-semibold text-brand-green dark:text-brand-lime">{{ $entri['pemeriksaan'] }}</span>
                            @if ($ttd)
                                <x-badge variant="success">Hasil Tersedia</x-badge>
                            @elseif ($gambar)
                                <x-badge variant="warning">Belum TTD-E</x-badge>
                            @else
                                <x-badge variant="gray">Menunggu gambar</x-badge>
                            @endif
                        </div>
                        <div class="mt-1 text-sm text-muted">{{ collect([\App\Support\Pacs\PemeriksaanAlat::KUNJUNGAN[$row['jalur']]['label'], $row['unit'], $row['dokter']])->filter()->implode(' · ') }}</div>
                        @if (filled($entri['klinis'] ?? ''))
                            <p class="mt-1 text-base text-body dark:text-gray-300"><span class="font-semibold">Klinis :</span> {{ $entri['klinis'] }}</p>
                        @endif
                    </div>
                    <div class="text-sm text-right text-muted shrink-0">
                        <div>{{ $gambar['waktu'] ?? $row['tanggal'] }}</div>
                        @if ($ttd)
                            <div class="text-sm">TTD-E <span class="font-semibold">{{ ($entri['bacaan']['drName'] ?? '') ?: ($ttd['nama'] ?? '') }}</span></div>
                        @endif
                    </div>
                </div>

                @can('penunjang.lihatHasil')
                    @if ($ttd || $gambar)
                        <div class="flex flex-wrap items-center gap-2 mt-3">
                            @if ($ttd)
                                <x-cetak-button wire:click="cetak('{{ $entri['nomor'] }}')" label="Cetak Hasil" />
                            @endif
                            @if (!empty($gambar['studyUid']))
                                <a href="{{ route('pacs.viewer', ['path' => 'viewer', 'StudyInstanceUIDs' => $gambar['studyUid']]) }}" target="_blank" rel="noopener">
                                    <x-outline-button type="button"><x-ikon nama="lihat" /> Lihat Gambar</x-outline-button>
                                </a>
                            @endif
                        </div>
                    @endif
                @endcan
            </div>
        @empty
            <div class="px-4 py-8 text-center">
                <p class="text-muted">{{ $regNo ? 'Tidak ada data pemeriksaan dengan alat' : 'Silakan pilih pasien terlebih dahulu' }}</p>
            </div>
        @endforelse
    </div>
</div>

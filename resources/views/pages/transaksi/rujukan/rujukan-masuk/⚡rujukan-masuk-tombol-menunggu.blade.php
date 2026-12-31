<?php
// Tombol "Permintaan Rujukan" + jumlah permintaan (IGD & Rawat Inap) yang belum dijawab.
// Dipasang di toolbar Pelayanan UGD. SATUSEHAT belum menyediakan pemberitahuan, jadi
// kotak masuk dicek berkala.
//
// Hemat: tiap komputer hanya membaca cache tiap 30 detik; SATUSEHAT ditanya paling sering
// sekali per JEDA_CEK_DETIK oleh SATU komputer, hasilnya dipakai semua. Menjawab di layar
// Rujukan Masuk ikut memperbarui cache yang sama (rujukanSimpanJumlahMenunggu).

use Livewire\Component;
use Livewire\Attributes\Isolate;
use Illuminate\Support\Facades\Cache;
use App\Http\Traits\SATUSEHAT\SatuSehatRujukanTrait;

// Isolate: SATUSEHAT yang lambat tidak boleh menahan permintaan komponen lain di halaman.
new #[Isolate] class extends Component {
    use SatuSehatRujukanTrait;

    private const JEDA_CEK_DETIK = 120;

    public function periksa(): void
    {
        if (!$this->bolehLihat() || now()->timestamp - $this->rujukanJumlahMenunggu()['dicekPada'] < self::JEDA_CEK_DETIK) {
            return;
        }

        // Komputer lain sedang bertanya → pakai angka terakhir, jangan ikut menunggu.
        if (!Cache::add('rujukan-masuk.sedang-dicek', true, 60)) {
            return;
        }

        try {
            $hasil = $this->rujukanTaskMasuk(catatSukses: false);
            $terbaca = $hasil['code'] >= 200 && $hasil['code'] < 300 && ($hasil['body']['resourceType'] ?? '') === 'Bundle';
            $this->rujukanSimpanJumlahMenunggu($terbaca ? $this->rujukanParsePermintaanMasuk($hasil['body']) : null);
        } finally {
            Cache::forget('rujukan-masuk.sedang-dicek');
        }
    }

    public function bukaRujukanMasuk(): void
    {
        $this->redirectRoute('rujukan.masuk', ['status' => 'menunggu'], navigate: true);
    }

    public function bolehLihat(): bool
    {
        return (bool) auth()->user()?->can('rujukan.masuk.lihat');
    }

    public function with(): array
    {
        return ['jumlah' => $this->rujukanJumlahMenunggu()];
    }
};
?>

<div>
    @if ($this->bolehLihat())
        <div wire:init="periksa" wire:poll.30s="periksa">
            <div class="text-xs whitespace-nowrap text-muted dark:text-gray-400" wire:offline.remove>
                @if ($jumlah['gagal'])
                    <span class="text-error-deep dark:text-red-300">Gagal dicek{{ $jumlah['waktu'] !== '' ? ', terakhir ' . substr($jumlah['waktu'], -5) : '' }}</span>
                @elseif ($jumlah['waktu'] === '')
                    Memeriksa...
                @else
                    IGD {{ $jumlah['igd'] }} · Rawat Inap {{ $jumlah['ranap'] }}{{ $jumlah['lain'] > 0 ? ' · Belum terbuka ' . $jumlah['lain'] : '' }} · {{ substr($jumlah['waktu'], -5) }}
                @endif
            </div>
            <div class="text-xs whitespace-nowrap text-error-deep dark:text-red-300" wire:offline>Jaringan terputus</div>

            <x-outline-button type="button" wire:click="bukaRujukanMasuk" class="mt-1 whitespace-nowrap"
                title="Permintaan rujukan dari RS lain yang belum disetujui atau ditolak{{ $jumlah['waktu'] !== '' ? ' (dicek ' . $jumlah['waktu'] . ')' : '' }}">
                Permintaan Rujukan
                @if ($jumlah['total'] > 0)
                    <x-badge variant="danger">{{ $jumlah['total'] }}</x-badge>
                @endif
            </x-outline-button>
        </div>
    @endif
</div>

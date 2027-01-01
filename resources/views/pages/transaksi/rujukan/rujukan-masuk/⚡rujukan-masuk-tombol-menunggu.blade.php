<?php
// Tombol "Permintaan Rujukan" + jumlah permintaan (IGD & Rawat Inap) yang belum dijawab.
// Dipasang di toolbar Pelayanan UGD. SATUSEHAT belum menyediakan pemberitahuan, jadi
// kotak masuk dicek berkala.
//
// Hemat: tiap komputer hanya membaca cache tiap 30 detik; SATUSEHAT ditanya paling sering
// sekali per JEDA_CEK_DETIK oleh SATU komputer, hasilnya dipakai semua. Menjawab di layar
// Rujukan Masuk ikut memperbarui cache yang sama (rujukanSimpanJumlahMenunggu).
//
// Bunyi: tiap cek mengirim daftar Task ID ke browser, browser membunyikan yang belum pernah
// dilihatnya. Bukan dari angka naik: satu dijawab + satu masuk = angkanya tetap.

use Livewire\Component;
use Livewire\Attributes\Isolate;
use Illuminate\Support\Facades\Cache;
use App\Http\Traits\SATUSEHAT\SatuSehatRujukanTrait;

// Isolate: SATUSEHAT yang lambat tidak boleh menahan permintaan komponen lain di halaman.
new #[Isolate] class extends Component {
    use SatuSehatRujukanTrait;

    private const JEDA_CEK_DETIK = 120;

    // Harus lebih lama dari satu kali baca semua halaman (KOTAK_MASUK_MAKS_DETIK + token).
    private const KUNCI_CEK_DETIK = 90;

    public function periksa(): void
    {
        if (!$this->bolehLihat()) {
            return;
        }

        $this->tanyaSatuSehatBilaPerlu();

        $jumlah = $this->rujukanJumlahMenunggu();
        $this->dispatch(
            'rujukan-masuk-menunggu-diperiksa',
            taskIdList: $jumlah['taskIdBaruList'],
            // false = masih angka lama karena komputer lain sedang bertanya; browser belum boleh
            // menjadikannya patokan "sudah terlihat", nanti berbunyi padahal halaman baru dibuka.
            pasti: $jumlah['gagal'] || !$this->perluDicek($jumlah),
        );
    }

    private function perluDicek(array $jumlah): bool
    {
        return now()->timestamp - $jumlah['dicekPada'] >= self::JEDA_CEK_DETIK;
    }

    private function tanyaSatuSehatBilaPerlu(): void
    {
        if (!$this->perluDicek($this->rujukanJumlahMenunggu())) {
            return;
        }

        // Komputer lain sedang bertanya → pakai angka terakhir, jangan ikut menunggu.
        if (!Cache::add('rujukan-masuk.sedang-dicek', true, self::KUNCI_CEK_DETIK)) {
            return;
        }

        try {
            // Komputer lain bisa saja baru selesai persis sebelum kunci ini didapat.
            if (!$this->perluDicek($this->rujukanJumlahMenunggu())) {
                return;
            }

            $hasil = $this->rujukanTaskMasuk(catatSukses: false);
            if ($hasil['terbaca']) {
                $this->rujukanSimpanJumlahMenunggu(
                    $this->rujukanParsePermintaanMasuk($hasil['body']),
                    $this->rujukanPermintaanTersensor($hasil['body']),
                    $hasil['lengkap'],
                );
            } else {
                $this->rujukanSimpanJumlahMenunggu(null);
            }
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
        {{-- keep-alive: tanpa ini Livewire hampir berhenti mengecek saat tab tidak di depan,
             padahal bunyi justru dibutuhkan waktu petugas sedang membuka tab lain.
             Bunyi dibuat Web Audio, jadi tidak ada berkas suara. --}}
        <div wire:init="periksa" wire:poll.keep-alive.30s="periksa"
            x-data="{
                konteks: null,
                bunyiSiap: false,
                bunyiDidukung: true,
                tertunda: false,
                halamanBaruDibuka: true,
                terlihat: new Set(),
                saatDisentuh: null,
                init() {
                    try {
                        this.konteks = new (window.AudioContext || window.webkitAudioContext)();
                    } catch (error) {
                        this.bunyiDidukung = false;
                        return;
                    }
                    this.konteks.onstatechange = () => this.cekBunyi();
                    this.saatDisentuh = () => this.nyalakan();
                    document.addEventListener('pointerup', this.saatDisentuh);
                    document.addEventListener('keydown', this.saatDisentuh);
                    this.cekBunyi();
                },
                destroy() {
                    document.removeEventListener('pointerup', this.saatDisentuh);
                    document.removeEventListener('keydown', this.saatDisentuh);
                    if (this.konteks) {
                        this.konteks.onstatechange = null;
                        this.konteks.close();
                    }
                },
                cekBunyi() {
                    this.bunyiSiap = this.konteks.state === 'running';
                    if (this.bunyiSiap && this.tertunda) {
                        this.bunyikan();
                    }
                },
                nyalakan() {
                    if (this.konteks && this.konteks.state !== 'running') {
                        this.konteks.resume().then(() => this.cekBunyi()).catch(() => {});
                    }
                },
                terima(hasil) {
                    const baru = hasil.taskIdList.filter((taskId) => !this.terlihat.has(taskId));
                    baru.forEach((taskId) => this.terlihat.add(taskId));
                    if (this.halamanBaruDibuka) {
                        this.halamanBaruDibuka = !hasil.pasti;
                        return;
                    }
                    if (baru.length > 0) {
                        this.bunyikan();
                    }
                },
                bunyikan() {
                    if (!this.konteks) {
                        return;
                    }
                    if (this.konteks.state !== 'running') {
                        this.tertunda = true;
                        this.nyalakan();
                        return;
                    }
                    this.tertunda = false;
                    [0, 0.25, 0.9, 1.15, 1.8, 2.05].forEach((jeda, urutan) => {
                        const mulai = this.konteks.currentTime + jeda;
                        const nada = this.konteks.createOscillator();
                        const volume = this.konteks.createGain();
                        nada.frequency.value = urutan % 2 === 0 ? 880 : 1175;
                        volume.gain.setValueAtTime(0.0001, mulai);
                        volume.gain.exponentialRampToValueAtTime(0.4, mulai + 0.02);
                        volume.gain.exponentialRampToValueAtTime(0.0001, mulai + 0.22);
                        nada.connect(volume).connect(this.konteks.destination);
                        nada.start(mulai);
                        nada.stop(mulai + 0.24);
                    });
                },
            }"
            x-on:rujukan-masuk-menunggu-diperiksa.window="terima($event.detail)">
            {{-- Penanda tersembunyi di luar baris status, supaya tetap terlihat saat gagal dicek atau jaringan putus. --}}
            <div class="flex gap-1">
                <div class="text-xs whitespace-nowrap text-muted dark:text-gray-400" wire:offline.remove>
                    @if ($jumlah['gagal'])
                        <span class="text-error-deep dark:text-red-300">Gagal dicek{{ $jumlah['waktu'] !== '' ? ', terakhir ' . substr($jumlah['waktu'], -5) : '' }}</span>
                    @elseif ($jumlah['waktu'] === '')
                        Memeriksa...
                    @else
                        IGD {{ $jumlah['igd'] }} · Rawat Inap {{ $jumlah['ranap'] }}{{ $jumlah['lain'] > 0 ? ' · Belum terbuka ' . $jumlah['lain'] : '' }}{{ $jumlah['lama'] > 0 ? ' · ' . $jumlah['lama'] . ' lama' : '' }}{{ $jumlah['tersembunyiLama'] > 0 ? ' · ' . $jumlah['tersembunyiLama'] . ' tersembunyi lama' : '' }} · {{ substr($jumlah['waktu'], -5) }}
                    @endif
                </div>
                <div class="text-xs whitespace-nowrap text-error-deep dark:text-red-300" wire:offline>Jaringan terputus</div>
                @if ($jumlah['tersembunyiBaru'] > 0)
                    <div class="text-xs font-semibold whitespace-nowrap text-error-deep dark:text-red-300"
                        title="{{ $jumlah['tersembunyiBaru'] }} rujukan disembunyikan SATUSEHAT, tidak termasuk angka di tombol. Cek portal SATUSEHAT Rujukan.">· {{ $jumlah['tersembunyiBaru'] }} tersembunyi</div>
                @endif
            </div>

            <x-outline-button type="button" wire:click="bukaRujukanMasuk" class="mt-1 whitespace-nowrap"
                title="Permintaan rujukan dari RS lain, masuk 24 jam terakhir, yang belum disetujui atau ditolak{{ $jumlah['waktu'] !== '' ? ' (dicek ' . $jumlah['waktu'] . ')' : '' }}">
                Permintaan Rujukan
                @if ($jumlah['total'] > 0)
                    <x-badge variant="danger">{{ $jumlah['total'] }}{{ $jumlah['lengkap'] ? '' : '+' }}</x-badge>
                @endif
            </x-outline-button>

            @if (!$jumlah['lengkap'])
                <div class="mt-1 text-xs font-semibold text-error-deep dark:text-red-300">
                    Belum lengkap, bisa ada permintaan lain
                </div>
            @endif

            <div wire:ignore>
                <button type="button" x-cloak x-show="bunyiDidukung && !bunyiSiap" x-on:click="nyalakan()"
                    class="mt-1 text-xs font-semibold underline text-error-deep dark:text-red-300">
                    Bunyi belum aktif, klik di sini
                </button>
                <div x-cloak x-show="!bunyiDidukung" class="mt-1 text-xs text-error-deep dark:text-red-300">
                    Browser ini tidak bisa membunyikan tanda
                </div>
            </div>
        </div>
    @endif
</div>

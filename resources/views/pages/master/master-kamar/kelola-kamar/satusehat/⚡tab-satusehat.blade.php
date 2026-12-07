<?php
// TAB SATUSEHAT — tarik Location kamar milik RS + pemetaan dua arah; Nonaktifkan/Aktifkan Location & Kosongkan UUID.
// Salah satu tab halaman Master Kamar (bar tab di ../../⚡master-kamar.blade.php);
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Dipasang pembungkus ../../⚡master-kamar.blade.php hanya saat tabnya aktif (bingkai tinggi tetap dari sana).
// Tabel pemetaan dua arah: App\Support\Kamar\PemetaanKamar + partial pemetaan-kamar.blade.php (dipakai 3 tab).

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\SATUSEHAT\LocationTrait;
use App\Support\Kamar\PemetaanKamar;

new class extends Component {
    use LocationTrait;

    /* --- Location SATUSEHAT (tab SATUSEHAT) — ringkas: id, nama, aktif, identifier room_id --- */
    public bool   $loadingSatuSehat     = false;
    public string $satuSehatError       = '';
    public array  $satuSehatData        = [];
    public bool   $sudahTarikSatuSehat  = false;
    /** Location milik poli (rsmst_polis.poli_uuid) — bukan kamar, tak ikut dipetakan */
    public int    $satuSehatPoliDiabaikan = 0;

    #[Computed]
    public function pemetaanSatuSehat(): ?array
    {
        if (!$this->sudahTarikSatuSehat || $this->satuSehatError !== '') {
            return null;
        }

        return PemetaanKamar::susun('satusehat', $this->satuSehatData);
    }

    /**
     * Tarik semua Location milik organisasi RS dari SATUSEHAT (GET Location?organization=…, ikuti link "next").
     * Location poli (rsmst_polis.poli_uuid) dibuang — bukan kamar. Baca saja, tak mengubah apa pun.
     */
    public function muatLocationSatuSehat(): void
    {
        $this->loadingSatuSehat = true;
        $this->satuSehatError   = '';
        $this->satuSehatData    = [];
        $this->satuSehatPoliDiabaikan = 0;

        try {
            $this->initializeSatuSehat();
            $orgId = (string) $this->organizationId;
            if ($orgId === '') {
                throw new \RuntimeException('Organization ID SATUSEHAT belum diisi (Sistem → Pengaturan Integrasi).');
            }

            $poliUuid = DB::table('rsmst_polis')->whereNotNull('poli_uuid')->pluck('poli_uuid')
                ->map(fn ($uuid) => trim((string) $uuid))->filter()->flip()->all();
            $sistemIdentifier = "http://sys-ids.kemkes.go.id/location/{$orgId}";

            $endpoint = 'Location?organization=' . rawurlencode($orgId);
            $semua = [];
            for ($halaman = 0; $endpoint !== null && $halaman < 30; $halaman++) {
                $bundle = $this->makeRequest('get', $endpoint);
                foreach ($bundle['entry'] ?? [] as $entry) {
                    $location = $entry['resource'] ?? [];
                    $idLocation = (string) ($location['id'] ?? '');
                    if ($idLocation === '' || isset($semua[$idLocation])) {
                        continue;
                    }
                    if (isset($poliUuid[$idLocation])) {
                        $this->satuSehatPoliDiabaikan++;
                        continue;
                    }
                    $kodeBisnis = '';
                    foreach ($location['identifier'] ?? [] as $identifier) {
                        if (($identifier['system'] ?? '') === $sistemIdentifier) {
                            $kodeBisnis = (string) ($identifier['value'] ?? '');
                            break;
                        }
                    }
                    $semua[$idLocation] = [
                        'kunci' => $idLocation,
                        'cadangan' => $kodeBisnis,
                        'kode' => $idLocation . ($kodeBisnis !== '' ? " · {$kodeBisnis}" : ''),
                        'nama' => (string) ($location['name'] ?? ''),
                        'aktif' => ($location['status'] ?? 'active') === 'active',
                        'jumlah' => null,
                    ];
                }

                // Halaman berikutnya: link "next" berupa URL penuh → jadikan endpoint relatif base URL.
                $endpoint = null;
                foreach ($bundle['link'] ?? [] as $link) {
                    if (($link['relation'] ?? '') === 'next' && !empty($link['url'])) {
                        $url = (string) $link['url'];
                        $endpoint = str_starts_with($url, (string) $this->baseUrl) ? substr($url, strlen((string) $this->baseUrl)) : null;
                    }
                }
            }
            $this->satuSehatData = array_values($semua);

            $jumlah = count($this->satuSehatData);
            $this->dispatch('toast', type: $jumlah === 0 ? 'info' : 'success',
                message: $jumlah === 0 ? 'Berhasil menarik, tapi tak ada Location kamar milik RS di SATUSEHAT.' : "Berhasil menarik {$jumlah} Location dari SATUSEHAT.");
        } catch (\Throwable $error) {
            $this->satuSehatError = method_exists($this, 'ringkasErrorSatuSehat') ? $this->ringkasErrorSatuSehat($error) : $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik Location SATUSEHAT: ' . $this->satuSehatError);
        }

        $this->sudahTarikSatuSehat = true;
        $this->loadingSatuSehat    = false;
    }

    /**
     * SATUSEHAT tak mengenal hapus Location — yang bisa: status active ⇄ inactive.
     * GET dulu lalu PUT resource UTUH (PUT hanya {id,status} akan menghapus nama/identifier/dll.).
     */
    #[Authorize('master.kamar.ubah')]
    public function ubahStatusLocationSatuSehat(string $locationId, string $status): void
    {
        if (!in_array($status, ['active', 'inactive'], true) || $locationId === '') {
            return;
        }
        try {
            $this->perbaruiLocation($locationId, fn (array $location) => ['status' => $status] + $location);
            $this->dispatch('toast', type: 'success', message: "Location {$locationId} kini " . ($status === 'active' ? 'aktif' : 'nonaktif') . ' di SATUSEHAT.');
            $this->muatLocationSatuSehat();
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Gagal ubah status Location: ' . $error->getMessage());
        }
    }

    /**
     * Samakan nama Location dengan nama kamar di master SIRUS. Nama diambil dari DB (bukan dari browser);
     * description ikut pola daftarkanUuidKamar ("Kamar Rawat Inap {nama}"). UUID tetap → Encounter lama aman.
     */
    #[Authorize('master.kamar.ubah')]
    public function samakanNamaLocation(string $locationId, string $roomId): void
    {
        $namaKamar = trim((string) DB::table('rsmst_rooms')->where('room_id', $roomId)->value('room_name'));
        if ($locationId === '' || $namaKamar === '') {
            $this->dispatch('toast', type: 'warning', message: 'Nama kamar di master kosong — tidak ada yang disamakan.');
            return;
        }
        try {
            $this->perbaruiLocation($locationId, fn (array $location) => ['name' => $namaKamar, 'description' => 'Kamar Rawat Inap ' . $namaKamar] + $location);
            $this->dispatch('toast', type: 'success', message: "Nama Location {$locationId} kini \"{$namaKamar}\" di SATUSEHAT.");
            $this->muatLocationSatuSehat();
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Gagal samakan nama Location: ' . $error->getMessage());
        }
    }

    /**
     * GET Location lalu PUT resource UTUH hasil $ubah — PUT sebagian ({id,status} saja) akan menghapus
     * nama/identifier/physicalType dll. di SATUSEHAT. meta dibuang (versionId diatur server).
     */
    private function perbaruiLocation(string $locationId, callable $ubah): void
    {
        $this->initializeSatuSehat();
        $location = $this->makeRequest('get', 'Location/' . rawurlencode($locationId));
        if (($location['resourceType'] ?? '') !== 'Location') {
            throw new \RuntimeException('Location ' . $locationId . ' tidak ditemukan.');
        }
        unset($location['meta']);
        $hasil = $this->makeRequest('put', 'Location/' . rawurlencode($locationId), $ubah($location));
        if (($hasil['resourceType'] ?? '') === 'OperationOutcome') {
            throw new \RuntimeException((string) ($hasil['issue'][0]['diagnostics'] ?? ($hasil['issue'][0]['details']['text'] ?? 'ditolak SATUSEHAT')));
        }
    }

    /**
     * Lepas kode yang tersimpan di master kamar tapi sudah tak ada di SATUSEHAT (status "putus") — supaya kamar
     * bisa didaftarkan ulang. Hanya menulis rsmst_rooms; tidak memanggil API.
     */
    #[Authorize('master.kamar.ubah')]
    public function kosongkanKodeKamar(string $roomId): void
    {
        if ($roomId === '') {
            return;
        }
        DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['room_uuid' => null]);
        $this->dispatch('toast', type: 'success', message: "Kode SATUSEHAT kamar {$roomId} dikosongkan — kamar siap didaftarkan ulang.");
        unset($this->pemetaanSatuSehat);
    }
};
?>

<div x-data="{ showBulk: false }" class="flex flex-col flex-1 overflow-hidden">
    <div class="px-5 py-3 border-b border-hairline-soft dark:border-gray-800 bg-surface-soft/50 dark:bg-gray-800/30 shrink-0">
        <div class="flex items-start gap-2 text-xs text-muted dark:text-gray-400">
            <svg class="w-4 h-4 shrink-0 mt-0.5 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <span>
                Kamar rawat inap dikirim ke SATUSEHAT sebagai <strong>Location</strong> (lokasi Encounter RI), tersimpan di kolom UUID Location master kamar.
                Tab ini menarik semua Location milik RS lalu mencocokkannya dua arah. Location poli dilewati.
                Pendaftaran / pengisian UUID tetap dari <strong>detail kamar</strong> di tab Master Bangsal (bingkai Location SATUSEHAT → Daftarkan ke SATUSEHAT).
            </span>
        </div>
    </div>

    <div class="flex items-center justify-between px-5 py-3 border-b border-hairline-soft dark:border-gray-800 shrink-0">
        <span class="text-sm font-semibold text-body dark:text-gray-200">
            Pemetaan Kamar SIRUS ⇄ Location SATUSEHAT
            @if ($sudahTarikSatuSehat && $satuSehatError === '')
                <span class="ml-2 text-xs font-normal text-muted dark:text-gray-400">{{ count($satuSehatData) }} Location kamar · {{ $satuSehatPoliDiabaikan }} Location poli dilewati</span>
            @endif
        </span>
        <x-secondary-button wire:click="muatLocationSatuSehat" wire:loading.attr="disabled" wire:target="muatLocationSatuSehat">
            <x-loading size="xs" wire:loading wire:target="muatLocationSatuSehat" class="mr-1" />
            <x-ikon nama="muat-ulang" ukuran="w-3 h-3" class="mr-1" wire:loading.remove wire:target="muatLocationSatuSehat" />
            <span wire:loading.remove wire:target="muatLocationSatuSehat">{{ $sudahTarikSatuSehat ? 'Perbarui Data' : 'Ambil Data SATUSEHAT' }}</span>
            <span wire:loading wire:target="muatLocationSatuSehat">Mengambil data…</span>
        </x-secondary-button>
    </div>

    @if ($satuSehatError !== '')
        <div class="px-5 py-4 bg-red-50 dark:bg-red-900/20 shrink-0 border-l-4 border-red-500">
            <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik Location dari SATUSEHAT</div>
            <div class="mt-1 text-xs text-red-600 dark:text-red-400 break-words">{{ $satuSehatError }}</div>
        </div>
    @endif

    <div wire:loading wire:target="muatLocationSatuSehat" class="flex-1 flex flex-col items-center justify-center text-sm text-muted-soft">
        <x-loading size="md" class="block mb-2" />
        Memuat Location dari SATUSEHAT…
    </div>

    <div wire:loading.remove wire:target="muatLocationSatuSehat" class="flex-1 overflow-auto">
        @php $petaSs = $this->pemetaanSatuSehat; @endphp
        @if ($petaSs !== null)
            @include('pages.master.master-kamar.kelola-kamar.pemetaan-kamar', ['peta' => $petaSs, 'namaSana' => 'SATUSEHAT', 'labelKode' => 'Location ID · Kode', 'labelJumlah' => null, 'sumber' => 'satusehat'])
        @elseif ($satuSehatError === '')
            <div class="px-5 py-10 text-sm italic text-center text-muted-soft dark:text-gray-500">
                Belum ada data. Klik <strong>Ambil Data SATUSEHAT</strong> untuk memuat.
            </div>
        @endif
    </div>
</div>

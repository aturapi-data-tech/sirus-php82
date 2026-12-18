<?php
// resources/views/pages/transaksi/rj/satu-sehat/kirim-nyeri-kesadaran.blade.php
// SATUSEHAT · Peta 3. Klinis → Observation (skala nyeri + tingkat kesadaran)
//   Sumber  : penilaian.nyeri[], pemeriksaan.tandaVital.tingkatKesadaran
//   Kirim   : ObservationTrait::createObservation + C03ObservationNyeriKesadaran → POST Observation · disimpan di satusehat.nyeriKesadaranObservationIds
//   Urutan  : sesudah penilaian
// Kirim Skala Nyeri (multi-entri) + Tingkat Kesadaran sebagai Observation.
//
// Sumber data — DUA node berbeda, keduanya sudah diisi petugas dan selama ini
// tidak pernah dikirim ke SATUSEHAT:
//   penilaian.nyeri[]     → multi-entri, bentuk lama & baru bercampur; WAJIB
//                           lewat NyeriOptions::daftarEntri() yang menyatukannya
//   screening.kesadaran   → tunggal: 'Sadar' | 'Mengantuk / Gelisah' | 'Tidak Sadar'
//
// Kode terminologi ada di App\Support\Terminologi\C03ObservationNyeriKesadaran,
// seluruhnya dari koleksi Postman resmi. Skala tanpa contoh resmi (VAS, FLACC,
// BPS, CPOT, PAINAD) sengaja TIDAK dikirim — dan jumlahnya dimunculkan di kartu
// serta disebut di toast, sesuai aturan "yang tak terkirim wajib dilaporkan".
//
// CATATAN: GCS TIDAK ikut di sini. EMR RJ memang punya field bernama 'gcs', tapi
// itu milik blok pemeriksaan penunjang 'emg' (Elektromiografi), bukan penilaian
// kesadaran umum — mengirimnya sebagai Glasgow Coma Score akan salah makna.

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Support\Options\NyeriOptions;
use App\Support\Terminologi\C03ObservationNyeriKesadaran;

new class extends Component {
    use EmrRJTrait, ObservationTrait;

    public ?string $rjNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $hasEncounter = false;
    public int $count = 0;          // Observation terkirim
    public int $nyeriSiap = 0;      // entri nyeri yang BISA dikirim
    public int $nyeriDilewati = 0;  // entri nyeri ber-skala tanpa kode resmi
    public bool $adaKesadaran = false;

    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /** Isi yang AKAN dikirim — memakai helper yang SAMA dengan kirim(). */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }

        $data = $this->findDataRJ($this->rjNo);
        $baris = [];

        foreach (NyeriOptions::daftarEntri($data['penilaian']['nyeri'] ?? []) as $urutan => $entri) {
            $node = $entri['nyeri'] ?? [];
            $kodeSkala = (string) ($node['nyeriMetode']['nyeriMetode'] ?? '');
            $skor = $node['nyeriMetode']['nyeriMetodeScore'] ?? null;
            $terkirim = C03ObservationNyeriKesadaran::nyeri($entri) !== [];

            $baris[] = [
                'label' => 'Nyeri ' . ($urutan + 1) . ($kodeSkala !== '' ? ' (' . $kodeSkala . ')' : ''),
                'nilai' => $terkirim
                    ? 'skor ' . $skor
                    : ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)
                        ? '(skala ' . $kodeSkala . ' belum punya kode resmi — dilewati)'
                        : '(tidak dikirim)'),
                'ket' => trim((string) ($entri['tglPenilaian'] ?? '')),
            ];
        }

        // Sama dengan kirim(): kesadaran pemeriksaan (AVPU) dulu, skrining sebagai cadangan.
        $kesadaran = trim((string) ($data['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? '')) ?: trim((string) ($data['screening']['kesadaran'] ?? ''));
        if ($kesadaran !== '') {
            $baris[] = ['label' => 'Tingkat kesadaran', 'nilai' => $kesadaran, 'ket' => ''];
        }

        return $baris;
    }

    public function mount(?string $rjNo = null, bool $hanyaPratinjau = false): void
    {
        $this->hanyaPratinjau = $hanyaPratinjau;
        $this->pratinjauTerbuka = $hanyaPratinjau;
        $this->rjNo = $rjNo;
        $this->reloadState();
    }

    #[On('rj-satu-sehat.refresh')]
    public function onRefresh(string $rjNo): void
    {
        if ((string) $this->rjNo !== $rjNo) {
            return;
        }
        $this->reloadState();
    }

    private function reloadState(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $data = $this->findDataRJ($this->rjNo);
        if (empty($data)) {
            return;
        }

        $satuSehat = $data['satusehat'] ?? [];
        $this->hasEncounter = !empty($satuSehat['encounterId']);
        $this->count = count($satuSehat['nyeriKesadaranObservationIds'] ?? []);

        $siap = 0;
        $lewat = 0;
        foreach (NyeriOptions::daftarEntri($data['penilaian']['nyeri'] ?? []) as $entri) {
            if (C03ObservationNyeriKesadaran::nyeri($entri) !== []) {
                $siap++;
                continue;
            }
            $kodeSkala = (string) ($entri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
            // Hanya dihitung "dilewati" bila petugas MEMANG memilih skala; entri
            // tanpa skala (dijawab tidak nyeri) bukan kehilangan data.
            if ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)) {
                $lewat++;
            }
        }
        $this->nyeriSiap = $siap;
        $this->nyeriDilewati = $lewat;
        $this->adaKesadaran = trim((string) ($data['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? '')) !== ''
            || trim((string) ($data['screening']['kesadaran'] ?? '')) !== '';
    }

    public function kirimForCurrent(): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        if (empty($this->rjNo)) {
            return;
        }
        $this->kirim($this->rjNo);
        $this->reloadState();
    }

    /** Pembungkus rantai "Kirim Semua" — wajib melapor apa pun hasilnya. */
    #[On('ss-nyeri-kesadaran-rj.kirim')]
    public function kirim(string $rjNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'nyeri-kesadaran');
    }

    public function kirimInti(string $rjNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ)) { $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.'); return; }

            $satuSehat = $dataRJ['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }
            if (!empty($satuSehat['nyeriKesadaranObservationIds'])) { $this->dispatch('toast', type: 'info', message: 'Nyeri & kesadaran sudah pernah dikirim.'); return; }

            $patientId = (string) (DB::table('rsmst_pasiens')->where('reg_no', $dataRJ['regNo'] ?? '')->value('patient_uuid') ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            $practitionerId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataRJ['drId'] ?? '')->value('dr_uuid') ?? '');

            $entriNyeri = NyeriOptions::daftarEntri($dataRJ['penilaian']['nyeri'] ?? []);
            // Kesadaran: tingkat kesadaran PEMERIKSAAN (AVPU) dulu, skrining awal sebagai cadangan.
            $tingkatKesadaran = trim((string) ($dataRJ['pemeriksaan']['tandaVital']['tingkatKesadaran'] ?? ''));
            $kesadaran = trim((string) ($dataRJ['screening']['kesadaran'] ?? ''));
            if (empty($entriNyeri) && $kesadaran === '' && $tingkatKesadaran === '') {
                $this->dispatch('toast', type: 'error', message: 'Tidak ada data Skala Nyeri maupun Tingkat Kesadaran.');
                return;
            }

            $idList = [];
            $dilewati = [];

            foreach ($entriNyeri as $entri) {
                $observationList = C03ObservationNyeriKesadaran::nyeri($entri);
                if ($observationList === []) {
                    $kodeSkala = (string) ($entri['nyeri']['nyeriMetode']['nyeriMetode'] ?? '');
                    if ($kodeSkala !== '' && !C03ObservationNyeriKesadaran::skalaDidukung($kodeSkala)) {
                        $dilewati[$kodeSkala] = true;
                    }
                    continue;
                }
                $payloadDasar = $this->baseFor($entri['tglPenilaian'] ?? '', $dataRJ, $patientId, $satuSehat['encounterId'], $practitionerId);
                foreach ($observationList as $observation) {
                    $respons = $this->createObservation(array_merge($payloadDasar, $observation));
                    if (!empty($respons['id'])) { $idList[] = $respons['id']; }
                }
            }

            // Waktu kesadaran mengikuti kunjungan.
            foreach (C03ObservationNyeriKesadaran::kesadaranRj($tingkatKesadaran, $kesadaran) as $observation) {
                $payloadDasar = $this->baseFor('', $dataRJ, $patientId, $satuSehat['encounterId'], $practitionerId);
                $respons = $this->createObservation(array_merge($payloadDasar, $observation));
                if (!empty($respons['id'])) { $idList[] = $respons['id']; }
            }

            $catatanLewat = $dilewati === [] ? '' : ' ' . count($dilewati) . ' skala dilewati (' . implode(', ', array_keys($dilewati)) . ') — belum ada kode resmi SATUSEHAT.';

            if (empty($idList)) {
                $this->dispatch('toast', type: 'info', message: 'Tidak ada yang bisa dikirim.' . $catatanLewat);
                return;
            }

            $satuSehat['nyeriKesadaranObservationIds'] = $idList;
            $this->saveResult($rjNo, $satuSehat);
            $this->dispatch('toast', type: $dilewati === [] ? 'success' : 'warning', message: 'Nyeri & kesadaran terkirim (' . count($idList) . ' observation).' . $catatanLewat);
            $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
        } catch (\Throwable $e) {
            // Simpan dulu id yang TERLANJUR terbentuk di SATUSEHAT sebelum melapor gagal —
            // tanpa ini resource-nya jadi yatim dan percobaan berikutnya menumpuk duplikat.
            try { if (isset($satuSehat)) { $this->saveResult($rjNo, $satuSehat); } } catch (\Throwable) {}
            $this->dispatch('toast', type: 'error', message: 'Nyeri & kesadaran gagal: ' . $e->getMessage());
        }
    }

    private function baseFor(string $waktu, array $dataRJ, string $patientId, string $encounterId, string $practitionerId): array
    {
        $waktu = trim($waktu);
        $isoDate = ($waktu !== '' ? $this->parseDate($waktu) : $this->parseDate($dataRJ['rjDate'] ?? ''))->toIso8601String();

        return [
            'patientId'     => $patientId,
            'encounterId'   => $encounterId,
            'performerId'   => $practitionerId,
            'effectiveDate' => $isoDate,
        ];
    }

    private function saveResult(string $rjNo, array $satuSehat): void
    {
        DB::transaction(function () use ($rjNo, $satuSehat) {
            $this->lockRJRow($rjNo);
            $data = $this->findDataRJ($rjNo);
            $data['satusehat'] = $satuSehat;
            $this->updateJsonRJ($rjNo, $data);
        });
    }

    private function parseDate(string $teksTanggal): Carbon
    {
        if (empty($teksTanggal)) { throw new \RuntimeException('tanggal sumber kosong — lengkapi datanya di EMR dulu (tidak diisi jam sekarang).'); }
        try { return Carbon::createFromFormat('d/m/Y H:i:s', $teksTanggal); } catch (\Throwable) {
            try { return Carbon::parse($teksTanggal); } catch (\Throwable) { throw new \RuntimeException("tanggal '{$teksTanggal}' tidak terbaca — betulkan datanya di EMR dulu (tidak diisi jam sekarang)."); }
        }
    }
};
?>

<div class="{{ $hanyaPratinjau
    ? 'p-3 border border-brand-green/30 rounded-xl bg-brand-green/5 dark:bg-brand-green/10 dark:border-brand-green/50'
    : 'p-4 bg-canvas border border-hairline shadow-sm rounded-xl dark:bg-gray-900 dark:border-gray-700' }}">
    <div class="flex items-center justify-between">
        <div class="flex items-center gap-3">
            @unless ($hanyaPratinjau)
            <div
                class="flex items-center justify-center w-8 h-8 rounded-full {{ $count > 0 ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500' }}">
                <span class="text-sm font-bold">13</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">Nyeri &amp; Kesadaran</div>
                <div class="text-xs text-muted dark:text-gray-400">
                    Skala nyeri per penilaian dan tingkat kesadaran dari skrining awal.
                    @if ($nyeriSiap > 0 || $adaKesadaran)
                        <span class="text-muted-soft">
                            {{ $nyeriSiap }} nyeri{{ $adaKesadaran ? ', 1 kesadaran' : '' }}.
                        </span>
                    @endif
                </div>
                @if ($nyeriDilewati > 0)
                    {{-- Yang tak terkirim tidak boleh hilang diam-diam --}}
                    <div class="mt-1 text-xs text-warning-deep dark:text-amber-400">
                        {{ $nyeriDilewati }} entri memakai skala yang belum punya kode resmi SATUSEHAT — tidak ikut terkirim.
                    </div>
                @endif
                @if ($count > 0)
                    <div class="mt-1 font-mono text-xs text-success dark:text-success">
                        {{ $count }} terkirim
                    </div>
                @endif
            </div>
        </div>
        @unless ($hanyaPratinjau)
        <x-primary-button type="button" wire:click="kirimForCurrent" wire:loading.attr="disabled" :disabled="!$hasEncounter"
            class="!bg-teal-600 hover:!bg-teal-700 {{ $count > 0 ? '!bg-emerald-600' : '' }}">
            <span wire:loading.remove wire:target="kirimForCurrent,kirim">
                <span class="inline-flex items-center gap-1.5">
                    <x-satu-sehat.ikon-tombol :selesai="$count > 0" jenis="kirim" />
                    {{ $count > 0 ? 'Terkirim' : 'Kirim' }}
                </span>
            </span>
            <span wire:loading wire:target="kirimForCurrent,kirim"><x-loading />...</span>
        </x-primary-button>
        @endunless
    </div>

    <x-satu-sehat.pratinjau :terbuka="$pratinjauTerbuka" :ringkas="$hanyaPratinjau"
        :baris="$pratinjauTerbuka ? $this->pratinjau : []"
        kosong="Belum ada penilaian nyeri maupun tingkat kesadaran — Kirim akan ditolak sampai salah satunya diisi." />
</div>

<?php
// resources/views/pages/transaksi/ri/satu-sehat/kirim-penilaian.blade.php
// SATUSEHAT · Peta 3. Klinis → Observation (risiko jatuh, gizi)
//   Sumber  : datadaftarri_json.penilaian.resikoJatuh[] · penilaian.gizi[]
//   Kirim   : ObservationTrait::createObservation + C05ObservationPenilaian → POST Observation · disimpan di satusehat.penilaianObservationIds
//   Urutan  : #20 sesudah Encounter
// Step 12 (RI): Kirim Penilaian (Observation) — Risiko Jatuh + Gizi.
//
// Sumber = datadaftarri_json → penilaian.resikoJatuh[] & penilaian.gizi[] (MULTI-ENTRI).
// Catatan struktur: tiap entri BERSARANG GANDA, mis. entri.resikoJatuh.kategoriResiko
// dan entri.resikoJatuh.resikoJatuhMetode.resikoJatuhMetodeScore. Waktu = entri.tglPenilaian.
//
// Pemetaan LOINC ada di App\Support\Terminologi\C05ObservationPenilaian (dipakai bareng sender UGD).

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Support\Terminologi\C05ObservationPenilaian;

new class extends Component {
    use EmrRITrait, ObservationTrait;

    public ?string $riHdrNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT RI): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $hasEncounter = false;
    public int $count = 0;       // jumlah Observation terkirim

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Isi yang AKAN dikirim, memanggil helper yang SAMA dengan kirim() —
     * resikoJatuhEntries() & giziEntries(). Tiap entri jadi satu Observation.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->riHdrNo)) {
            return [];
        }

        $data = $this->findDataRI($this->riHdrNo);
        $baris = [];

        foreach ($this->resikoJatuhEntries($data) as $urutan => $entri) {
            $skor = $entri['skor'] ?? ($entri['totalSkor'] ?? null);
            $kategori = $entri['kategori'] ?? ($entri['hasil'] ?? '');
            $baris[] = [
                'label' => 'Risiko jatuh ' . ($urutan + 1),
                'nilai' => trim(($skor !== null ? 'skor ' . $skor : '') . ($kategori !== '' ? ' · ' . $kategori : '')) ?: '(nilai kosong)',
                'ket' => trim((string) ($entri['waktuPemeriksaan'] ?? ($entri['tglPenilaian'] ?? ''))),
            ];
        }

        foreach ($this->giziEntries($data) as $urutan => $entri) {
            $bb = $entri['beratBadan'] ?? ($entri['bb'] ?? null);
            $tb = $entri['tinggiBadan'] ?? ($entri['tb'] ?? null);
            $imt = $entri['imt'] ?? null;
            $isi = [];
            if (!empty($bb)) { $isi[] = "BB {$bb} kg"; }
            if (!empty($tb)) { $isi[] = "TB {$tb} cm"; }
            if (!empty($imt)) { $isi[] = "IMT {$imt}"; }
            $baris[] = [
                'label' => 'Gizi ' . ($urutan + 1),
                'nilai' => implode(' · ', $isi) ?: '(nilai kosong)',
                'ket' => trim((string) ($entri['waktuPemeriksaan'] ?? ($entri['tglPenilaian'] ?? ''))),
            ];
        }

        return $baris;
    }

    public int $jatuhCount = 0;  // entri risiko jatuh tersedia
    public int $giziCount = 0;   // entri gizi tersedia

    public function mount(?string $riHdrNo = null, bool $hanyaPratinjau = false): void
    {
        $this->hanyaPratinjau = $hanyaPratinjau;
        $this->pratinjauTerbuka = $hanyaPratinjau;
        $this->riHdrNo = $riHdrNo;
        $this->reloadState();
    }

    #[On('ri-satu-sehat.refresh')]
    public function onRefresh(string $riHdrNo): void
    {
        if ((string) $this->riHdrNo !== $riHdrNo) {
            return;
        }
        $this->reloadState();
    }

    private function reloadState(): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        $data = $this->findDataRI($this->riHdrNo);
        if (empty($data)) {
            return;
        }
        $satuSehat = $data['satusehat'] ?? [];
        $this->hasEncounter = !empty($satuSehat['encounterId']);
        $this->count = count($satuSehat['penilaianObservationIds'] ?? []);
        $this->jatuhCount = count($this->resikoJatuhEntries($data));
        $this->giziCount = count($this->giziEntries($data));
    }

    /** @return array<int, array> */
    private function resikoJatuhEntries(array $data): array
    {
        // Hanya DAFTAR entri. Format lama = satu objek template skala (label + skor 0, bukan penilaian
        // sungguhan) — diabaikan; dulu ikut di-loop & pratinjau gagal ("string + int" pada indeks).
        $daftar = $data['penilaian']['resikoJatuh'] ?? [];
        return is_array($daftar) && array_is_list($daftar) ? $daftar : [];
    }

    /** @return array<int, array> */
    private function giziEntries(array $data): array
    {
        // Hanya DAFTAR entri. Format lama = satu objek template skala (label + skor 0, bukan penilaian
        // sungguhan) — diabaikan; dulu ikut di-loop & pratinjau gagal ("string + int" pada indeks).
        $daftar = $data['penilaian']['gizi'] ?? [];
        return is_array($daftar) && array_is_list($daftar) ? $daftar : [];
    }

    public function kirimForCurrent(): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        if (empty($this->riHdrNo)) {
            return;
        }
        $this->kirim($this->riHdrNo);
        $this->reloadState();
    }

    /**
     * Pembungkus untuk rantai "Kirim Semua": apa pun hasilnya — berhasil, ditolak
     * SATUSEHAT, atau berhenti di guard — langkah ini WAJIB memberi kabar, supaya
     * orkestrator bisa melanjutkan. Tanpa ini rantai menggantung diam-diam pada
     * langkah pertama yang gagal, dan petugas cuma melihat modal yang membeku.
     */
    #[On('ss-penilaian-ri.kirim')]
    public function kirim(string $riHdrNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($riHdrNo);
        $this->dispatch('ri-satu-sehat.langkah-selesai', langkah: 'penilaian');
    }

    public function kirimInti(string $riHdrNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataRI = $this->findDataRI($riHdrNo);
            if (empty($dataRI)) { $this->dispatch('toast', type: 'error', message: 'Data Rawat Inap tidak ditemukan.'); return; }

            $satuSehat = $dataRI['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }
            if (!empty($satuSehat['penilaianObservationIds'])) { $this->dispatch('toast', type: 'info', message: 'Penilaian sudah pernah dikirim.'); return; }

            $patientId = $this->getPatientIHS($dataRI['regNo'] ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            $practitionerId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataRI['drId'] ?? '')->value('dr_uuid') ?? '');

            $jatuhEntries = $this->resikoJatuhEntries($dataRI);
            $giziEntries = $this->giziEntries($dataRI);
            if (empty($jatuhEntries) && empty($giziEntries)) {
                $this->dispatch('toast', type: 'error', message: 'Tidak ada data Penilaian (risiko jatuh / gizi).');
                return;
            }

            $idList = [];

            foreach ($jatuhEntries as $entri) {
                $payloadDasar = $this->baseFor($entri, $dataRI, $patientId, $satuSehat['encounterId'], $practitionerId);
                foreach (C05ObservationPenilaian::resikoJatuh($entri) as $observation) {
                    $respons = $this->createObservation(array_merge($payloadDasar, $observation));
                    if (!empty($respons['id'])) $idList[] = $respons['id'];
                }
            }

            foreach ($giziEntries as $entri) {
                $payloadDasar = $this->baseFor($entri, $dataRI, $patientId, $satuSehat['encounterId'], $practitionerId);
                foreach (C05ObservationPenilaian::gizi($entri) as $observation) {
                    $respons = $this->createObservation(array_merge($payloadDasar, $observation));
                    if (!empty($respons['id'])) $idList[] = $respons['id'];
                }
            }

            if (empty($idList)) { $this->dispatch('toast', type: 'error', message: 'Tidak ada nilai penilaian valid untuk dikirim.'); return; }

            $satuSehat['penilaianObservationIds'] = $idList;
            $this->saveResult($riHdrNo, $satuSehat);
            $this->dispatch('toast', type: 'success', message: 'Penilaian berhasil dikirim (' . count($idList) . ' observation).');
            $this->dispatch('ri-satu-sehat.refresh', riHdrNo: $riHdrNo);
        } catch (\Throwable $e) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum melapor
            // gagal. Tanpa ini id-nya hangus padahal resource-nya SUDAH ada di sana,
            // lalu percobaan berikutnya menumpuk resource yatim — persis penyebab
            // diagnosa macet permanen dulu (lihat sender Condition). Dibungkus try
            // sendiri supaya kegagalan menyimpan tidak menutupi error aslinya.
            try { if (isset($satuSehat)) { $this->saveResult($riHdrNo, $satuSehat); } } catch (\Throwable) {}
            $this->dispatch('toast', type: 'error', message: 'Penilaian gagal: ' . $e->getMessage());
        }
    }

    /** Payload dasar (subject/encounter/performer/waktu) untuk satu entri penilaian. */
    private function baseFor(array $entry, array $dataRI, string $patientId, string $encounterId, string $practitionerId): array
    {
        $waktu = trim((string) ($entry['tglPenilaian'] ?? ''));
        $isoDate = ($waktu !== '' ? $this->parseDate($waktu) : $this->parseDate($dataRI['entryDate'] ?? ''))->toIso8601String();

        return [
            'patientId'     => $patientId,
            'encounterId'   => $encounterId,
            'performerId'   => $practitionerId,
            'effectiveDate' => $isoDate,
        ];
    }

    private function getPatientIHS(string $regNo): string
    {
        if (empty($regNo)) return '';
        return (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    private function saveResult(string $riHdrNo, array $satuSehat): void
    {
        DB::transaction(function () use ($riHdrNo, $satuSehat) {
            $this->lockRIRow($riHdrNo);
            $data = $this->findDataRI($riHdrNo);
            $data['satusehat'] = $satuSehat;
            $this->updateJsonRI((int) $riHdrNo, $data);
        });
    }

    private function parseDate(string $teksTanggal): Carbon
    {
        if (empty($teksTanggal)) throw new \RuntimeException('tanggal sumber kosong — lengkapi datanya di EMR dulu (tidak diisi jam sekarang).');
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
                <span class="text-sm font-bold">19</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">Penilaian</div>
                <div class="text-xs text-muted dark:text-gray-400">
                    Risiko jatuh (skor &amp; kategori) dan gizi (BB, TB, IMT).
                    @if ($jatuhCount > 0 || $giziCount > 0)
                        <span class="text-muted-soft">{{ $jatuhCount }} risiko jatuh, {{ $giziCount }} gizi.</span>
                    @endif
                </div>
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
        kosong="Belum ada penilaian risiko jatuh maupun gizi — Kirim akan ditolak sampai salah satunya diisi." />
</div>

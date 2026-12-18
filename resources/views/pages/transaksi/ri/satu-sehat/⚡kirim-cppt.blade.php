<?php
// resources/views/pages/transaksi/ri/satu-sehat/kirim-cppt.blade.php
// SATUSEHAT · Peta 3. Klinis → ClinicalImpression (asesmen A pada CPPT)
//   Sumber  : datadaftarri_json.cppt[] (1 entri = 1 ClinicalImpression, cpptId UUID)
//   Kirim   : ClinicalImpressionTrait::createClinicalImpression → POST ClinicalImpression · disimpan di satusehat.cpptClinicalImpressionIds
//   Urutan  : #19 sesudah Encounter
// Kirim CPPT (SOAP) → ClinicalImpression (asesmen "A") — RI.
//
// Sumber = datadaftarri_json → cppt[] (multi-entri, tiap entri punya cpptId UUID stabil).
// 1 entri CPPT = 1 ClinicalImpression. summary = ringkasan SOAP; effective = tglCPPT.
//
// assessorId (Practitioner IHS) WAJIB untuk ClinicalImpression. CPPT ditulis berbagai PPA
// (dokter/perawat/gizi/farmasi) yang sebagian belum punya IHS → MVP pakai DPJP (dr_uuid)
// sebagai assessor untuk semua entri.
//
// Guard incremental: ss['cpptClinicalImpressionIds'] = { cpptId: clinicalImpressionId }.
// Entri yang sudah terkirim dilewati, jadi CPPT baru bisa dikirim menyusul.

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\SATUSEHAT\ClinicalImpressionTrait;

new class extends Component {
    use EmrRITrait, ClinicalImpressionTrait;

    public ?string $riHdrNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT RI): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $hasEncounter = false;
    public int $count = 0;       // jumlah CPPT sudah terkirim (ClinicalImpression)

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Entri CPPT yang AKAN dikirim, dari sumber yang SAMA dengan kirim().
     * Satu entri = satu ClinicalImpression, jadi tiap baris di sini mewakili satu
     * resource yang berangkat — bukan sekadar ringkasan.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->riHdrNo)) {
            return [];
        }

        $baris = [];
        foreach (($this->findDataRI($this->riHdrNo)['cppt'] ?? []) as $urutan => $entri) {
            $profesi = trim((string) ($entri['profession'] ?? ''));
            $tanggal = trim((string) ($entri['tglCPPT'] ?? ''));
            $baris[] = [
                'label' => 'CPPT ' . ($urutan + 1),
                'nilai' => $profesi ?: '(profesi kosong)',
                'ket' => $tanggal,
            ];
        }

        return $baris;
    }

    public int $entryCount = 0;  // jumlah entri CPPT tersedia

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
        $this->count = count($satuSehat['cpptClinicalImpressionIds'] ?? []);
        $this->entryCount = count($data['cppt'] ?? []);
    }

    /** Ringkas SOAP jadi satu teks summary. */
    private function soapSummary(array $soap): string
    {
        $bagianList = [];
        foreach (['subjective' => 'S', 'objective' => 'O', 'assessment' => 'A', 'plan' => 'P'] as $key => $label) {
            $nilai = trim((string) ($soap[$key] ?? ''));
            if ($nilai !== '') {
                $bagianList[] = "{$label}: {$nilai}";
            }
        }
        return implode("\n", $bagianList);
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
    #[On('ss-cppt-ri.kirim')]
    public function kirim(string $riHdrNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($riHdrNo);
        $this->dispatch('ri-satu-sehat.langkah-selesai', langkah: 'cppt');
    }

    public function kirimInti(string $riHdrNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataRI = $this->findDataRI($riHdrNo);
            if (empty($dataRI)) { $this->dispatch('toast', type: 'error', message: 'Data Rawat Inap tidak ditemukan.'); return; }

            $satuSehat = $dataRI['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }

            $patientId = $this->getPatientIHS($dataRI['regNo'] ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            // Assessor = DPJP (fallback MVP untuk semua entri CPPT).
            $assessorId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataRI['drId'] ?? '')->value('dr_uuid') ?? '');
            if (empty($assessorId)) { $this->dispatch('toast', type: 'error', message: 'IHS DPJP (dr_uuid) kosong — lengkapi di master dokter.'); return; }

            $entries = $dataRI['cppt'] ?? [];
            if (empty($entries)) { $this->dispatch('toast', type: 'error', message: 'Belum ada CPPT untuk dikirim.'); return; }

            $sentMap = $satuSehat['cpptClinicalImpressionIds'] ?? [];
            $newSent = 0;

            foreach ($entries as $entry) {
                $cpptId = (string) ($entry['cpptId'] ?? '');
                if ($cpptId === '' || isset($sentMap[$cpptId])) {
                    continue; // tanpa id stabil / sudah terkirim → skip
                }

                $summary = $this->soapSummary($entry['soap'] ?? []);
                if ($summary === '') {
                    continue; // tak ada isi SOAP
                }

                $effective = $this->parseDate((string) ($entry['tglCPPT'] ?? ($dataRI['entryDate'] ?? '')));
                $profesi = trim((string) ($entry['profession'] ?? ''));

                $respons = $this->createClinicalImpression([
                    'patientId'   => $patientId,
                    'encounterId' => $satuSehat['encounterId'],
                    'assessorId'  => $assessorId,
                    'summary'     => $summary,
                    'description' => trim('CPPT ' . $profesi . ' — ' . (string) ($entry['tglCPPT'] ?? '')),
                    'effective'   => $effective->toIso8601String(),
                    'date'        => $effective->toIso8601String(),
                ]);

                if (!empty($respons['id'])) {
                    $sentMap[$cpptId] = $respons['id'];
                    $newSent++;
                }
            }

            if ($newSent === 0) {
                $this->dispatch('toast', type: 'info', message: 'Tidak ada CPPT baru untuk dikirim (semua sudah terkirim).');
                return;
            }

            $satuSehat['cpptClinicalImpressionIds'] = $sentMap;
            $this->saveResult($riHdrNo, $satuSehat);
            $this->dispatch('toast', type: 'success', message: "CPPT berhasil dikirim ({$newSent} entri baru).");
            $this->dispatch('ri-satu-sehat.refresh', riHdrNo: $riHdrNo);
        } catch (\Throwable $e) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum melapor
            // gagal. Tanpa ini id-nya hangus padahal resource-nya SUDAH ada di sana,
            // lalu percobaan berikutnya menumpuk resource yatim — persis penyebab
            // diagnosa macet permanen dulu (lihat sender Condition). Dibungkus try
            // sendiri supaya kegagalan menyimpan tidak menutupi error aslinya.
            try { if (isset($satuSehat)) { $this->saveResult($riHdrNo, $satuSehat); } } catch (\Throwable) {}
            $this->dispatch('toast', type: 'error', message: 'CPPT gagal: ' . $e->getMessage());
        }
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
                <span class="text-sm font-bold">18</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">ClinicalImpression <span class="text-xs font-normal text-muted">(CPPT)</span></div>
                <div class="text-xs text-muted dark:text-gray-400">
                    Catatan perkembangan SOAP. Assessor = DPJP.
                    @if ($entryCount > 0)
                        <span class="text-muted-soft">{{ $count }}/{{ $entryCount }} entri terkirim.</span>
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
            class="!bg-teal-600 hover:!bg-teal-700 {{ $count > 0 && $count >= $entryCount ? '!bg-emerald-600' : '' }}">
            <span wire:loading.remove wire:target="kirimForCurrent,kirim">
                    <span class="inline-flex items-center gap-1.5">
                        <x-satu-sehat.ikon-tombol :selesai="$count > 0 && $count >= $entryCount" jenis="kirim" />
                        {{ $count > 0 && $count >= $entryCount ? 'Terkirim' : 'Kirim' }}
                    </span>
                </span>
            <span wire:loading wire:target="kirimForCurrent,kirim"><x-loading />...</span>
        </x-primary-button>
        @endunless
    </div>

    <x-satu-sehat.pratinjau :terbuka="$pratinjauTerbuka" :ringkas="$hanyaPratinjau"
        :baris="$pratinjauTerbuka ? $this->pratinjau : []"
        kosong="Belum ada entri CPPT — Kirim akan ditolak." />
</div>

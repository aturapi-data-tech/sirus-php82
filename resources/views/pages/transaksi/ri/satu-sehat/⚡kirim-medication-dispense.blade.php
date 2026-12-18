<?php
// resources/views/pages/transaksi/ri/satu-sehat/kirim-medication-dispense.blade.php
// SATUSEHAT · Peta 5. Obat → MedicationDispense (KFA)
//   Sumber  : datadaftarri_json.eresepHdr[].eresep[] + taskId6/taskId7 per lembar
//   Kirim   : MedicationDispenseTrait::createMedicationDispense + E01MedicationKfa + E03MedicationRequestItem (authorizingPrescription) → POST MedicationDispense · disimpan di satusehat.medicationDispenseIds
//   Urutan  : #15, WAJIB sesudah medication-request
// Kirim Obat Diserahkan (MedicationDispense) — RI.
//
// Sumber = eresepHdr[].eresep[] (obat non-racikan), KFA via immst_products.
// obatList() = E01MedicationKfa::nonRacikanList, sama dgn kirim-medication-request (urutan sama) →
// tiap dispense sejajar 1:1 dengan medicationRequestIds & mereferensikannya.
// WAJIB: MedicationRequest dikirim lebih dulu (butuh mrIds). Racikan belum ditangani.
// whenPrepared/HandedOver = taskId6 / taskId7 lembar resepnya; keduanya kosong → obat dilewati + dilaporkan.

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\SATUSEHAT\MedicationDispenseTrait;
use App\Support\Terminologi\E03MedicationRequestItem;
use App\Support\Terminologi\E01MedicationKfa;

new class extends Component {
    use EmrRITrait, MedicationDispenseTrait;

    public ?string $riHdrNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT RI): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $hasRequest = false;
    public int $count = 0;

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Obat yang AKAN diserahkan, memakai peta yang SAMA dengan kirim() —
     * E03MedicationRequestItem::ambil(). Peta inilah yang menautkan tiap penyerahan
     * ke resep yang benar; kalau ia kosong, kirim() memang membatalkan diri.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->riHdrNo)) {
            return [];
        }

        $data = $this->findDataRI($this->riHdrNo);
        $itemList = E03MedicationRequestItem::ambil($data['satusehat'] ?? [], $data);
        if (empty($itemList)) {
            return [];
        }

        $baris = [];
        foreach ($itemList as $urutan => $item) {
            $jenis = ($item['jenis'] ?? '') === 'racikan' ? 'Racikan' : 'Non-racikan';
            $baris[] = [
                'label' => $jenis . ' ' . ($urutan + 1),
                'nilai' => (string) ($item['display'] ?? ($item['kunci'] ?? '-')),
                'ket' => trim('qty ' . ($item['qty'] ?? 1) . ' · ' . ($item['kode'] ? 'KFA ' . $item['kode'] : 'racikan')),
            ];
        }

        return $baris;
    }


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
        $this->hasRequest = !empty($satuSehat['encounterId']) && !empty($satuSehat['medicationRequestIds']);
        $this->count = count($satuSehat['medicationDispenseIds'] ?? []);
    }

    /**
     * Daftar obat non-racikan ber-KFA — helper yang SAMA dengan kirim-medication-request,
     * jadi urutannya sejajar dengan medicationRequestIds. Tiap item membawa resepDate &
     * taskIdPelayanan lembar resepnya (waktu siap/serah).
     */
    private function obatList(array $dataRI): array
    {
        return E01MedicationKfa::nonRacikanList($dataRI);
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
    #[On('ss-medication-dispense-ri.kirim')]
    public function kirim(string $riHdrNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($riHdrNo);
        $this->dispatch('ri-satu-sehat.langkah-selesai', langkah: 'medication-dispense');
    }

    public function kirimInti(string $riHdrNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataRI = $this->findDataRI($riHdrNo);
            if (empty($dataRI)) { $this->dispatch('toast', type: 'error', message: 'Data Rawat Inap tidak ditemukan.'); return; }

            $satuSehat = $dataRI['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }
            $mrIds = $satuSehat['medicationRequestIds'] ?? [];
            if (empty($mrIds)) { $this->dispatch('toast', type: 'error', message: 'Kirim Resep (MedicationRequest) terlebih dahulu.'); return; }
            if (!empty($satuSehat['medicationDispenseIds'])) { $this->dispatch('toast', type: 'info', message: 'Obat diserahkan sudah pernah dikirim.'); return; }

            $patientId = $this->getPatientIHS($dataRI['regNo'] ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            $performerId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataRI['drId'] ?? '')->value('dr_uuid') ?? '');
            if (empty($performerId)) { $this->dispatch('toast', type: 'error', message: 'IHS dokter (dr_uuid) kosong.'); return; }

            $orgId       = config('satusehat.organization_id');
            $patientName = $dataRI['regName'] ?? '';

            $obatList = $this->obatList($dataRI);
            if (empty($obatList)) { $this->dispatch('toast', type: 'error', message: 'Tidak ada obat ber-KFA untuk diserahkan.'); return; }

            $satuSehat['medicationDispenseIds'] = [];
            $tanpaJamSerah = [];
            foreach ($obatList as $indeks => $obat) {
                $mrId = $mrIds[$indeks] ?? null;
                if (empty($mrId)) continue; // tak sejajar dgn MedicationRequest → skip

                $nomorUrut = $indeks + 1;
                $itemId = "{$riHdrNo}-{$nomorUrut}";
                // Jam task 6/7 lembar resepnya; satu terisi → dipakai keduanya; kosong → dilewati & dilaporkan
                $task = $obat['taskIdPelayanan'] ?? [];
                $jamSiap = trim((string) ($task['taskId6'] ?? '')) ?: trim((string) ($task['taskId7'] ?? ''));
                $jamSerah = trim((string) ($task['taskId7'] ?? '')) ?: $jamSiap;
                if ($jamSiap === '') {
                    $tanpaJamSerah[] = $obat['display'] . ' (resep ' . ($obat['resepDate'] ?? '-') . ')';
                    continue;
                }
                $jamSiapIso = $this->parseDate($jamSiap)->toIso8601String();
                $jamSerahIso = $this->parseDate($jamSerah)->toIso8601String();

                $respons = $this->createMedicationDispense([
                    'orgId' => $orgId, 'registrationId' => $obat['code'], 'prescriptionItemId' => $itemId,
                    'medContainedId' => "meddisp-{$itemId}",
                    'medicationCode' => $obat['code'], 'medicationDisplay' => $obat['display'],
                    'medicationFormCode' => 'BS066', 'medicationFormDisplay' => 'Tablet',
                    'medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound',
                    'patientId' => $patientId, 'patientName' => $patientName, 'encounterId' => $satuSehat['encounterId'],
                    'status' => 'completed', 'category' => 'inpatient',
                    'whenPrepared' => $jamSiapIso, 'whenHandedOver' => $jamSerahIso,
                    'performer' => [['actor' => ['reference' => "Practitioner/{$performerId}"]]],
                    'dosageInstruction' => [],
                    'authorizingPrescription' => ['reference' => "MedicationRequest/{$mrId}"],
                    // Satuan pakai v3-orderableDrugForm (pola yang sudah dipakai
                    // KirimRawatJalanTrait). CodeSystem kfa-satuan DITOLAK SATUSEHAT:
                    // "Invalid coding system ... kfa-satuan (RuleNumber: 10050)".
                    'quantity' => ['value' => max(1, $obat['qty']), 'unit' => 'Tablet', 'system' => 'http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm', 'code' => 'TAB'],
                    // daysSupply TIDAK dikirim — dulu di-hardcode 1 hari (angka karangan). Contoh alur
                    // apikesehatan.com pun tak mengirimnya.
                    'receiver' => ['reference' => "Patient/{$patientId}", 'display' => $patientName],
                ]);
                if (!empty($respons['id'])) $satuSehat['medicationDispenseIds'][] = $respons['id'];
            }

            $pesanTanpaJam = $tanpaJamSerah === [] ? '' : ' ' . count($tanpaJamSerah) . ' obat dilewati — jam penyiapan/penyerahan (task 6/7 Apotek) belum tercatat: ' . implode('; ', $tanpaJamSerah) . '.';
            if (empty($satuSehat['medicationDispenseIds'])) { $this->dispatch('toast', type: 'error', message: 'Tidak ada obat yang bisa diserahkan.' . $pesanTanpaJam); return; }

            $this->saveResult($riHdrNo, $satuSehat);
            $count = count($satuSehat['medicationDispenseIds']);
            $this->dispatch('toast', type: $tanpaJamSerah === [] ? 'success' : 'warning', message: "Obat diserahkan berhasil dikirim ({$count} item)." . $pesanTanpaJam);
            $this->dispatch('ri-satu-sehat.refresh', riHdrNo: $riHdrNo);
        } catch (\Throwable $e) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum melapor
            // gagal. Tanpa ini id-nya hangus padahal resource-nya SUDAH ada di sana,
            // lalu percobaan berikutnya menumpuk resource yatim — persis penyebab
            // diagnosa macet permanen dulu (lihat sender Condition). Dibungkus try
            // sendiri supaya kegagalan menyimpan tidak menutupi error aslinya.
            try { if (isset($satuSehat)) { $this->saveResult($riHdrNo, $satuSehat); } } catch (\Throwable) {}
            $this->dispatch('toast', type: 'error', message: 'Obat diserahkan gagal: ' . $e->getMessage());
        }
    }

    private function parseDate(string $teksTanggal): Carbon
    {
        if (empty($teksTanggal)) throw new \RuntimeException('tanggal sumber kosong — lengkapi datanya di EMR dulu (tidak diisi jam sekarang).');
        try { return Carbon::createFromFormat('d/m/Y H:i:s', $teksTanggal); } catch (\Throwable) {
            try { return Carbon::parse($teksTanggal); } catch (\Throwable) { throw new \RuntimeException("tanggal '{$teksTanggal}' tidak terbaca — betulkan datanya di EMR dulu (tidak diisi jam sekarang)."); }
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
                <span class="text-sm font-bold">14</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">MedicationDispense</div>
                <div class="text-xs text-muted dark:text-gray-400">Obat diserahkan (butuh MedicationRequest dulu).</div>
                @if ($count > 0)
                    <div class="mt-1 font-mono text-xs text-success dark:text-success">
                        {{ $count }} terkirim
                    </div>
                @endif
            </div>
        </div>
        @unless ($hanyaPratinjau)
        <x-primary-button type="button" wire:click="kirimForCurrent" wire:loading.attr="disabled" :disabled="!$hasRequest"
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
        kosong="Resep belum dikirim atau rincian itemnya tak bisa dipastikan — Dispense akan ditolak." />
</div>

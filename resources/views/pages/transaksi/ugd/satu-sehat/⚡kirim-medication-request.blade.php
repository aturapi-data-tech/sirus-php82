<?php
// resources/views/pages/transaksi/ugd/satu-sehat/kirim-medication-request.blade.php
// SATUSEHAT · Peta 5. Obat → MedicationRequest (KFA)
//   Sumber  : datadaftarugd_json.eresep (non-racikan & racikan)
//   Kirim   : MedicationRequestTrait::createMedicationRequest + E01MedicationKfa / E02MedicationCompoundKfa → POST MedicationRequest
//             · disimpan di satusehat.medicationRequestIds/medicationRequestItems
//   Urutan  : sesudah procedure; WAJIB sebelum medication-dispense & telaah-resep
// Step 5: Kirim Resep Obat (MedicationRequest, KFA). Sumber: dataDaftarUGD['eresep'].

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\SATUSEHAT\MedicationRequestTrait;
use App\Support\EresepJson;
use App\Support\Terminologi\E01MedicationKfa;
use App\Support\Terminologi\E02MedicationCompoundKfa;

new class extends Component {
    use EmrUGDTrait, MedicationRequestTrait;

    public ?string $rjNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $hasEncounter = false;
    public int $count = 0;

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Isi yang AKAN dikirim, memanggil E01MedicationKfa::nonRacikanList() yang SAMA dengan
     * kirim(). Obat TANPA productId sengaja ikut dihitung dan dilaporkan sebagai
     * baris tersendiri: itu justru yang paling perlu dilihat petugas, karena obat
     * tersebut TIDAK akan berangkat dan tak ada pesan error apa pun untuknya.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }

        $data = $this->findDataUGD($this->rjNo);
        $tanpaKfa = 0;
        $baris = [];

        foreach (E01MedicationKfa::nonRacikanList($data, $tanpaKfa) as $urutan => $obat) {
            $baris[] = [
                'label' => 'Obat ' . ($urutan + 1),
                'nilai' => (string) ($obat['display'] ?? '-'),
                'ket' => 'KFA ' . ($obat['code'] ?? '-') . ' · qty ' . ($obat['qty'] ?? 1),
            ];
        }

        if ($tanpaKfa > 0) {
            $baris[] = [
                'label' => 'TIDAK dikirim',
                'nilai' => $tanpaKfa . ' obat tanpa kode KFA',
                'ket' => 'productId kosong di Master Obat — dilewati diam-diam oleh pengiriman',
            ];
        }

        return $baris;
    }

    public int $racikanSiap = 0;    // grup racikan yang semua bahannya ber-KFA
    public int $racikanTakSiap = 0; // grup racikan yang bahannya belum bisa dipetakan
    public int $siapKirim = 0;      // obat non-racikan yang sudah punya kode KFA
    public int $obatTanpaKfa = 0;   // non-racikan yang dilewati: productId/KFA kosong

    public function mount(?string $rjNo = null, bool $hanyaPratinjau = false): void
    {
        $this->hanyaPratinjau = $hanyaPratinjau;
        $this->pratinjauTerbuka = $hanyaPratinjau;
        $this->rjNo = $rjNo;
        $this->reloadState();
    }

    #[On('ugd-satu-sehat.refresh')]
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
        $data = $this->findDataUGD($this->rjNo);
        if (empty($data)) {
            return;
        }
        $satuSehat = $data['satusehat'] ?? [];
        $this->hasEncounter = !empty($satuSehat['encounterId']);
        $this->count = count($satuSehat['medicationRequestIds'] ?? []);
        // Racikan dikirim sebagai compound bila SEMUA bahannya bisa dipetakan ke
        // KFA; sisanya dilaporkan di kartu supaya tak hilang diam-diam.
        $ringkasRacikan = E02MedicationCompoundKfa::ringkas($data);
        $this->racikanSiap = $ringkasRacikan['siap'];
        $this->racikanTakSiap = $ringkasRacikan['takSiap'];

        $tanpaKfa = 0;
        $this->siapKirim = count(E01MedicationKfa::nonRacikanList($data, $tanpaKfa));
        $this->obatTanpaKfa = $tanpaKfa;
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

    /**
     * Pembungkus untuk rantai "Kirim Semua": apa pun hasilnya — berhasil, ditolak
     * SATUSEHAT, atau berhenti di guard — langkah ini WAJIB memberi kabar, supaya
     * orkestrator bisa melanjutkan. Tanpa ini rantai menggantung diam-diam pada
     * langkah pertama yang gagal, dan petugas cuma melihat modal yang membeku.
     */
    #[On('ss-medication-request-ugd.kirim')]
    public function kirim(string $rjNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($rjNo);
        $this->dispatch('ugd-satu-sehat.langkah-selesai', langkah: 'medication-request');
    }

    public function kirimInti(string $rjNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataUGD = $this->findDataUGD($rjNo);
            if (empty($dataUGD)) { $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.'); return; }

            $satuSehat = $dataUGD['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }
            if (!empty($satuSehat['medicationRequestIds'])) { $this->dispatch('toast', type: 'info', message: 'Resep obat sudah pernah dikirim.'); return; }

            $patientId = $this->getPatientIHS($dataUGD['regNo'] ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            $practitionerId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataUGD['drId'] ?? '')->value('dr_uuid') ?? '');
            $ugdDate = $this->parseDate($dataUGD['rjDate'] ?? '');
            $orgId = config('satusehat.organization_id');
            $drDesc = $dataUGD['drDesc'] ?? '';
            $patientName = $dataUGD['regName'] ?? '';

            $obatTanpaKfa = 0;
            $obatList = E01MedicationKfa::nonRacikanList($dataUGD, $obatTanpaKfa);
            $racikanList = E02MedicationCompoundKfa::grupList($dataUGD);
            $adaRacikanSiap = array_filter($racikanList, fn($grup) => $grup['siap']) !== [];

            if (empty($obatList) && !$adaRacikanSiap) {
                $this->dispatch('toast', type: 'error',
                    message: 'Tidak ada obat yang bisa dikirim: belum ada padanan kode KFA di Master Obat.');
                return;
            }

            $satuSehat['medicationRequestIds'] = [];
            $satuSehat['medicationRequestItems'] = [];
            foreach ($obatList as $indeks => $obat) {
                $kfaCode = $obat['code'];
                $kfaDisplay = $obat['display'];

                $itemId = "{$rjNo}-" . ($indeks + 1);
                $respons = $this->createMedicationRequest([
                    'registrationId' => $kfaCode, 'orgId' => $orgId, 'medContainedId' => "med-{$itemId}",
                    'medicationCode' => $kfaCode, 'medicationDisplay' => $kfaDisplay,
                    'medicationFormCode' => 'BS066', 'medicationFormDisplay' => 'Tablet',
                    'medicationTypeCode' => 'NC', 'medicationTypeDisplay' => 'Non-compound',
                    'prescriptionId' => $rjNo, 'prescriptionItemId' => $itemId,
                    'patientId' => $patientId, 'patientName' => $patientName,
                    'encounterId' => $satuSehat['encounterId'], 'requesterId' => $practitionerId, 'requesterName' => $drDesc,
                    // Encounter UGD kelasnya EMER (rawat jalan darurat), bukan rawat inap —
                    // kategorinya ikut 'outpatient' seperti RJ, bukan 'inpatient'.
                    'authoredOn' => $ugdDate->toIso8601String(), 'category' => 'outpatient',
                    // Playbook IGD 18b (pola RJ): resep aktif (default trait 'completed' keliru untuk resep baru);
                    // aturan pakai sebagai teks signa e-resep (tanpa menafsir ke timing terstruktur).
                    'status' => 'active',
                    'dosageInstruction' => $obat['signa'] !== '' ? [['text' => $obat['signa']]] : [],
                    'dispenseRequest' => [], 'reasonReference' => [],
                ]);
                if (!empty($respons['id'])) {
                    $satuSehat['medicationRequestIds'][] = $respons['id'];
                    // Peta eksplisit untuk MedicationDispense: tanpa ini dispense harus
                    // menebak pasangan resepnya lewat urutan daftar.
                    $satuSehat['medicationRequestItems'][] = [
                        'id' => $respons['id'],
                        'jenis' => 'nonRacikan',
                        'kunci' => $obat['productId'],
                        'kode' => $kfaCode,
                        'display' => $kfaDisplay,
                        'qty' => $obat['qty'],
                    ];
                }
            }


            // ── RACIKAN (compound) ──────────────────────────────────────────
            // Campurannya tak punya kode KFA; yang ber-KFA adalah tiap bahannya.
            // Grup yang bahannya tak lengkap TIDAK dikirim dan dilaporkan apa adanya.
            $racikanTerkirim = 0;
            $racikanGagal = [];
            foreach ($racikanList as $grup) {
                if (!$grup['siap']) {
                    $racikanGagal[] = "{$grup['noRacikan']} ({$grup['alasan']})";
                    continue;
                }

                $nomorItem = count($satuSehat['medicationRequestIds']) + 1;
                $itemIdRacikan = "$rjNo-{$nomorItem}";
                $namaRacikan = 'Racikan ' . $grup['noRacikan'] . ' (' . $grup['jumlahBahan'] . ' bahan)';

                $respons = $this->createMedicationRequest([
                    'registrationId' => "RACIKAN-{$itemIdRacikan}", 'orgId' => $orgId,
                    'medContainedId' => "med-{$itemIdRacikan}",
                    'medicationCode' => '', 'medicationDisplay' => $namaRacikan,
                    'ingredient' => E02MedicationCompoundKfa::fhirIngredient($grup['bahanList']),
                    'medicationFormCode' => 'BS066', 'medicationFormDisplay' => 'Tablet',
                    'medicationTypeCode' => 'SD', 'medicationTypeDisplay' => 'Compound',
                    'prescriptionId' => $rjNo, 'prescriptionItemId' => $itemIdRacikan,
                    'patientId' => $patientId, 'patientName' => $patientName,
                    'encounterId' => $satuSehat['encounterId'], 'requesterId' => $practitionerId, 'requesterName' => $drDesc,
                    'authoredOn' => $ugdDate->toIso8601String(), 'category' => 'outpatient',
                    'status' => 'active',
                    'dosageInstruction' => [], 'dispenseRequest' => [], 'reasonReference' => [],
                ]);
                if (!empty($respons['id'])) {
                    $satuSehat['medicationRequestIds'][] = $respons['id'];
                    $satuSehat['medicationRequestItems'][] = [
                        'id' => $respons['id'],
                        'jenis' => 'racikan',
                        'kunci' => $grup['noRacikan'],
                        'kode' => '',
                        'display' => $namaRacikan,
                        'qty' => 1,
                    ];
                    $racikanTerkirim++;
                }
            }

            $this->saveResult($rjNo, $satuSehat);

            // Yang tak terkirim WAJIB dilaporkan — lihat catatan App\Support\EresepJson.
            $pesan = 'Resep obat berhasil dikirim (' . count($satuSehat['medicationRequestIds']) . ' item).';
            if ($racikanTerkirim > 0) {
                $pesan .= " Termasuk {$racikanTerkirim} obat racikan.";
            }
            if ($racikanGagal !== []) {
                $pesan .= ' ' . count($racikanGagal) . ' racikan tidak dikirim — ' . implode('; ', $racikanGagal) . '.';
            }
            if ($obatTanpaKfa > 0) {
                $pesan .= " {$obatTanpaKfa} obat dilewati karena belum ada kode KFA di Master Obat.";
            }
            $this->dispatch('toast', type: 'success', message: $pesan);
            $this->dispatch('ugd-satu-sehat.refresh', rjNo: $rjNo);
        } catch (\Throwable $e) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum melapor
            // gagal. Tanpa ini id-nya hangus padahal resource-nya SUDAH ada di sana,
            // lalu percobaan berikutnya menumpuk resource yatim — persis penyebab
            // diagnosa macet permanen dulu (lihat sender Condition). Dibungkus try
            // sendiri supaya kegagalan menyimpan tidak menutupi error aslinya.
            try { if (isset($satuSehat)) { $this->saveResult($rjNo, $satuSehat); } } catch (\Throwable) {}
            $this->dispatch('toast', type: 'error', message: 'Resep obat gagal: ' . $e->getMessage());
        }
    }

    private function getPatientIHS(string $regNo): string
    {
        if (empty($regNo)) return '';
        return (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    private function saveResult(string $rjNo, array $satuSehat): void
    {
        DB::transaction(function () use ($rjNo, $satuSehat) {
            $this->lockUGDRow($rjNo);
            $data = $this->findDataUGD($rjNo);
            $data['satusehat'] = $satuSehat;
            $this->updateJsonUGD((int) $rjNo, $data);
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
                <span class="text-sm font-bold">6</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">Medication Request</div>
                <div class="text-xs text-muted dark:text-gray-400">
                    Resep obat (KFA). Non-racikan: {{ $siapKirim }} siap kirim.
                    @if ($racikanSiap > 0)
                        Racikan: {{ $racikanSiap }} siap kirim.
                    @endif
                    @if ($racikanTakSiap > 0)
                        <span class="text-amber-600 dark:text-amber-400">{{ $racikanTakSiap }} racikan bahannya belum ber-KFA.</span>
                    @endif
                    @if ($obatTanpaKfa > 0)
                        <span class="text-amber-600 dark:text-amber-400">{{ $obatTanpaKfa }} obat belum ber-KFA di Master Obat.</span>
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
        kosong="Tidak ada obat ber-KFA yang siap dikirim — cek productId di Master Obat." />
</div>

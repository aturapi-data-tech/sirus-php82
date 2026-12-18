<?php
// resources/views/pages/transaksi/rj/satu-sehat/kirim-observation.blade.php
// SATUSEHAT · Peta 3. Klinis → Observation (LOINC tanda vital, vital-signs)
//   Sumber  : pemeriksaan.tandaVital, pemeriksaan.nutrisi
//   Kirim   : ObservationTrait::createObservation + C01ObservationTandaVital → POST Observation · disimpan di satusehat.observationIds
//   Urutan  : sesudah condition
// Step 3: Kirim Tanda Vital

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Support\Terminologi\C01ObservationTandaVital;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\SATUSEHAT\ObservationTrait;

new class extends Component {
    use EmrRJTrait, ObservationTrait;

    public ?string $rjNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $hasEncounter = false;
    public int $count = 0;

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman 13 kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Isi yang AKAN dikirim, dibaca dari sumber yang SAMA dengan kirim() —
     * pemeriksaan.tandaVital — supaya pratinjau tak bisa berbeda dari kenyataan.
     * Nilai kosong sengaja TIDAK ditampilkan: kirim() juga melewatinya, jadi
     * menampilkannya justru membuat petugas mengira ada yang akan berangkat.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }

        $tandaVital = $this->findDataRJ($this->rjNo)['pemeriksaan']['tandaVital'] ?? [];
        $baris = [];

        $sistolik = $tandaVital['sistolik'] ?? null;
        $distolik = $tandaVital['distolik'] ?? null;
        if (!empty($sistolik) && !empty($distolik)) {
            $baris[] = ['label' => 'Tekanan darah', 'nilai' => "{$sistolik}/{$distolik} mm[Hg]", 'ket' => 'LOINC 85354-9'];
        }

        foreach ([
            ['frekuensiNadi', 'Nadi', 'x/menit', '8867-4'],
            ['suhu', 'Suhu', '°C', '8310-5'],
            ['frekuensiNafas', 'Pernapasan', 'x/menit', '9279-1'],
            ['spo2', 'Saturasi O₂', '%', '59408-5'],
        ] as [$key, $label, $satuan, $loinc]) {
            $nilai = $tandaVital[$key] ?? null;
            if (empty($nilai)) {
                continue;
            }
            $baris[] = ['label' => $label, 'nilai' => "{$nilai} {$satuan}", 'ket' => 'LOINC ' . $loinc];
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
        $this->count = count($satuSehat['observationIds'] ?? []);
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
    #[On('ss-observation-rj.kirim')]
    public function kirim(string $rjNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'observation');
    }

    public function kirimInti(string $rjNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ)) { $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan.'); return; }

            $satuSehat = $dataRJ['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }
            if (!empty($satuSehat['observationIds'])) { $this->dispatch('toast', type: 'info', message: 'Tanda vital sudah pernah dikirim.'); return; }

            $patientId = $this->getPatientIHS($dataRJ['regNo'] ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            $practitionerId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataRJ['drId'] ?? '')->value('dr_uuid') ?? '');
            $rjDate = $this->parseDate($dataRJ['rjDate'] ?? '');
            $isoDate = $rjDate->toIso8601String();

            // Tanda vital RJ bersarang di pemeriksaan.tandaVital — sama seperti UGD & RI.
            // Tidak ada node 'pemeriksaanFisik' maupun 'tandaVital' di akar JSON RJ.
            $tandaVital = $dataRJ['pemeriksaan']['tandaVital'] ?? [];
            if (empty($tandaVital)) { $this->dispatch('toast', type: 'error', message: 'Tidak ada data tanda vital.'); return; }

            $satuSehat['observationIds'] = [];
            $payloadDasar = ['patientId' => $patientId, 'encounterId' => $satuSehat['encounterId'], 'performerId' => $practitionerId, 'effectiveDate' => $isoDate];

            // TD — key JSON EMR: sistolik / distolik.
            $sistolik = $tandaVital['sistolik'] ?? null; $distolik = $tandaVital['distolik'] ?? null;
            if (!empty($sistolik) && !empty($distolik)) {
                $tekananDarah = C01ObservationTandaVital::TEKANAN_DARAH;
                $respons = $this->createObservation(array_merge($payloadDasar, [
                    'code' => $tekananDarah['panel'],
                    'components' => [
                        ['code' => ['coding' => [$tekananDarah['sistolik']]], 'valueQuantity' => ['value' => (float) $sistolik, 'unit' => $tekananDarah['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $tekananDarah['unit']]],
                        ['code' => ['coding' => [$tekananDarah['distolik']]], 'valueQuantity' => ['value' => (float) $distolik, 'unit' => $tekananDarah['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $tekananDarah['unit']]],
                    ],
                ]));
                if (!empty($respons['id'])) $satuSehat['observationIds'][] = $respons['id'];
            }

            // Nadi, Suhu, RR, SpO2 — peta di C01ObservationTandaVital (juga dibaca layar Coding SATUSEHAT).
            $vitalTunggal = collect(C01ObservationTandaVital::VITAL_TUNGGAL)
                ->map(fn($peta, $kunci) => [...$peta, 'val' => $tandaVital[$kunci] ?? null])
                ->values()
                ->all();
            foreach ($vitalTunggal as $vital) {
                if (empty($vital['val'])) continue;
                $respons = $this->createObservation(array_merge($payloadDasar, [
                    'code' => ['system' => 'http://loinc.org', 'code' => $vital['loinc'], 'display' => $vital['display']],
                    'valueQuantity' => ['value' => (float) $vital['val'], 'unit' => $vital['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $vital['ucum']],
                ]));
                if (!empty($respons['id'])) $satuSehat['observationIds'][] = $respons['id'];
            }

            // Antropometri BB/TB (pemeriksaan.nutrisi) — empty() sekaligus melewati nilai "0".
            $nutrisi = $dataRJ['pemeriksaan']['nutrisi'] ?? [];
            foreach (C01ObservationTandaVital::ANTROPOMETRI as $kunci => $peta) {
                if (empty($nutrisi[$kunci]) || !is_numeric($nutrisi[$kunci])) continue;
                $respons = $this->createObservation(array_merge($payloadDasar, [
                    'code' => ['system' => 'http://loinc.org', 'code' => $peta['loinc'], 'display' => $peta['display']],
                    'valueQuantity' => ['value' => (float) $nutrisi[$kunci], 'unit' => $peta['unit'], 'system' => 'http://unitsofmeasure.org', 'code' => $peta['ucum']],
                ]));
                if (!empty($respons['id'])) $satuSehat['observationIds'][] = $respons['id'];
            }

            if (empty($satuSehat['observationIds'])) { $this->dispatch('toast', type: 'error', message: 'Tidak ada nilai vital valid untuk dikirim.'); return; }

            $this->saveResult($rjNo, $satuSehat);
            $count = count($satuSehat['observationIds']);
            $this->dispatch('toast', type: 'success', message: "Tanda vital berhasil dikirim ({$count} item).");
            $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
        } catch (\Throwable $e) {
            // Simpan dulu yang sudah TERLANJUR terbentuk di SATUSEHAT sebelum melapor
            // gagal. Tanpa ini id-nya hangus padahal resource-nya SUDAH ada di sana,
            // lalu percobaan berikutnya menumpuk resource yatim — persis penyebab
            // diagnosa macet permanen dulu (lihat sender Condition). Dibungkus try
            // sendiri supaya kegagalan menyimpan tidak menutupi error aslinya.
            try { if (isset($satuSehat)) { $this->saveResult($rjNo, $satuSehat); } } catch (\Throwable) {}
            $this->dispatch('toast', type: 'error', message: 'Tanda vital gagal: ' . $e->getMessage());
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
            $this->lockRJRow($rjNo);
            $data = $this->findDataRJ($rjNo);
            $data['satusehat'] = $satuSehat;
            $this->updateJsonRJ($rjNo, $data);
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
                <span class="text-sm font-bold">3</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">Observation</div>
                <div class="text-xs text-muted dark:text-gray-400">Tanda vital, hasil lab.</div>
                @if ($count > 0)
                    <div class="mt-1 font-mono text-xs text-success dark:text-success">
                        {{ $count }} terkirim
                    </div>
                @endif
            </div>
        </div>
        @unless ($hanyaPratinjau)
        <x-primary-button type="button" wire:click="kirimForCurrent" wire:loading.attr="disabled"
            :disabled="!$hasEncounter" class="!bg-teal-600 hover:!bg-teal-700 {{ $count > 0 ? '!bg-emerald-600' : '' }}">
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
        kosong="Belum ada tanda vital di EMR — Kirim akan ditolak sampai tanda vital diisi." />
</div>

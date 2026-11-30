<?php

use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait;

    public bool $isFormLocked = false;
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public ?int $rjNo = null;
    /**
     * IRISAN dokumen: empat cabang yang dikelola komponen ini. Dua terakhir sekaligus
     * model form (`wire:model.live="diagnosisFreeText"`).
     */
    public array $diagnosis = [];
    public array $procedure = [];
    public string $diagnosisFreeText = '';
    public string $procedureFreeText = '';

    /** Penanda kunjungan sudah dimuat lewat open(). */
    public bool $dokumenTermuat = false;

    public ?string $diagnosaId = null;
    public ?string $procedureId = null;

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->diagnosis = $this->normalisasiDiagnosis($data['diagnosis'] ?? []);
        $this->procedure = $data['procedure'] ?? [];
        $this->diagnosisFreeText = (string) ($data['diagnosisFreeText'] ?? '');
        $this->procedureFreeText = (string) ($data['procedureFreeText'] ?? '');
    }
    protected array $renderAreas = ['modal-diagnosis-ugd'];

    /* ===============================
     | MOUNT
     =============================== */
    /**
     * rjNo datang lewat PROP dari induk EMR UGD (seksi lahir di dalam @if($rjNo)),
     * bukan lagi lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan — masih dipanggil dari daftar-ugd (diagnosa-ugd-actions).
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-diagnosis-ugd']);

        if (filled($rjNo)) {
            $this->openDiagnosis($rjNo);
        }
    }

    /* ===============================
     | OPEN
     =============================== */
    #[On('open-rm-diagnosa-ugd')]
    public function openDiagnosis(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }

        $this->rjNo = $rjNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->dokumenTermuat = true;

        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);
        $this->incrementVersion('modal-diagnosis-ugd');
    }

    /*
     | Entri legacy: komponen ini dikloning dari RJ, sehingga ±8.400 kunjungan lama
     | menyimpan id detail sebagai `rjDtlDtl` (barisnya tetap ada di rstxn_ugddtls
     | dengan id yang sama). Tanpa normalisasi, tombol hapus melempar
     | "Undefined array key ugdDtlDtl". Key lama dibiarkan ikut tersimpan supaya
     | pembaca lain tidak berubah; yang ditambah hanya `ugdDtlDtl`.
     */
    private function normalisasiDiagnosis(array $daftarDiagnosis): array
    {
        foreach ($daftarDiagnosis as &$diagnosa) {
            if (!is_array($diagnosa)) {
                continue;
            }
            if (!isset($diagnosa['ugdDtlDtl']) && isset($diagnosa['rjDtlDtl'])) {
                $diagnosa['ugdDtlDtl'] = (int) $diagnosa['rjDtlDtl'];
            }
            $diagnosa['ugdDtlDtl'] = isset($diagnosa['ugdDtlDtl']) ? (int) $diagnosa['ugdDtlDtl'] : null;
        }
        unset($diagnosa);

        return array_values($daftarDiagnosis);
    }

    /* ===============================
     | SAVE JSON — private helper
     | Dipanggil dari dalam transaksi yang sudah ada lockUGDRow()-nya.
     | Patch hanya key diagnosis + procedure + freeText.
     =============================== */
    private function syncDiagnosisJson(): void
    {
        $data = $this->findDataUGD($this->rjNo);

        if (empty($data)) {
            throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
        }

        $data['diagnosis'] = $this->diagnosis;
        $data['procedure'] = $this->procedure;
        $data['diagnosisFreeText'] = $this->diagnosisFreeText;
        $data['procedureFreeText'] = $this->procedureFreeText;

        $this->updateJsonUGD($this->rjNo, $data);
    }

    /* ===============================
     | SAVE (event + explicit call dari footer)
     =============================== */
    #[On('save-rm-diagnosa-ugd')]
    public function save(bool $silent = false): void
    {
        if ($this->isFormLocked) {
            return;
        }

        if (!$this->dokumenTermuat) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan, silakan buka ulang form.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockUGDRow($this->rjNo);
                $this->syncDiagnosisJson();
            });

            $this->incrementVersion('modal-diagnosis-ugd');
            $this->dispatch('refresh-after-ugd.saved');
            // Silent saat save-all (mis. tombol E-Resep) → cegah toast bertumpuk.
            if (! $silent) {
                $this->dispatch('toast', type: 'success', message: 'Diagnosis berhasil disimpan.');
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | LOV DIAGNOSA SELECTED
     =============================== */
    #[On('lov.selected.ugdFormDiagnosaRm')]
    public function ugdFormDiagnosaRm(string $target, array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah diagnosa.');
            return;
        }

        $diagnosaId = $payload['diag_id'] ?? ($payload['icdx'] ?? null);
        $diagnosaDesc = $payload['diag_desc'] ?? ($payload['description'] ?? '');
        $icdx = $payload['icdx'] ?? $diagnosaId;

        if (!$diagnosaId) {
            $this->dispatch('toast', type: 'error', message: 'Data diagnosa tidak valid.');
            return;
        }

        $this->insertDiagnosaICD10($diagnosaId, $diagnosaDesc, $icdx);
        $this->diagnosaId = null;
    }

    private function insertDiagnosaICD10(string $diagnosaId, string $diagnosaDesc, string $icdx): void
    {
        try {
            DB::transaction(function () use ($diagnosaId, $diagnosaDesc, $icdx) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Insert ke tabel transaksi
                $lastInserted = DB::table('rstxn_ugddtls')->select(DB::raw('nvl(max(rjdtl_dtl)+1,1) as rjdtl_dtl_max'))->first();

                DB::table('rstxn_ugddtls')->insert([
                    'rjdtl_dtl' => $lastInserted->rjdtl_dtl_max,
                    'rj_no' => $this->rjNo,
                    'diag_id' => $diagnosaId,
                ]);

                DB::table('rstxn_ugdhdrs')
                    ->where('rj_no', $this->rjNo)
                    ->update(['rj_diagnosa' => 'D']);

                // 3. Tambah ke array lokal
                //    Auto-Primary hanya kalau (belum ada Primary) AND (accpdx='Y'). User bisa ubah manual via dropdown.
                $existing = collect($this->diagnosis ?? []);
                $hasPrimary = $existing->where('kategoriDiagnosa', 'Primary')->isNotEmpty();
                $accpdx = DB::table('rsmst_mstdiags')->where('diag_id', $diagnosaId)->value('accpdx');
                $kategoriDiagnosa = (!$hasPrimary && $accpdx === 'Y') ? 'Primary' : 'Secondary';

                $this->diagnosis[] = [
                    'diagId' => $diagnosaId,
                    'diagDesc' => $diagnosaDesc,
                    'icdX' => $icdx,
                    'ketdiagnosa' => 'Keterangan Diagnosa',
                    'kategoriDiagnosa' => $kategoriDiagnosa,
                    'ugdDtlDtl' => $lastInserted->rjdtl_dtl_max,
                    'rjNo' => $this->rjNo,
                ];

                // 4. Sync JSON — row sudah di-lock
                $this->syncDiagnosisJson();

                // 5. Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah Diagnosa UGD — ' . $icdx . ' ' . $diagnosaDesc, 'MR');
            });

            // 6. Notify — di luar transaksi
            $this->afterSave('Diagnosis berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menambah diagnosa: ' . $e->getMessage());
        }
    }

    public function removeDiagnosaICD10(int $ugdDtlDtl): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus diagnosa.');
            return;
        }
        if ($ugdDtlDtl <= 0) {
            // Tanpa id, filter `!= 0` di bawah akan ikut membuang entri ber-id null lainnya.
            $this->dispatch('toast', type: 'error', message: 'Entri diagnosa ini tidak punya id detail, tidak bisa dihapus dari sini.');
            return;
        }

        try {
            DB::transaction(function () use ($ugdDtlDtl) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // Tangkap identitas entri sebelum dihapus
                $row = collect($this->diagnosis ?? [])->firstWhere('ugdDtlDtl', $ugdDtlDtl);
                $ket = trim(($row['icdX'] ?? ($row['diagId'] ?? '-')) . ' ' . ($row['diagDesc'] ?? ''));

                // 2. Hapus dari tabel
                DB::table('rstxn_ugddtls')->where('rjdtl_dtl', $ugdDtlDtl)->where('rj_no', $this->rjNo)->delete();

                // 3. Hapus dari array lokal
                $this->diagnosis = collect($this->diagnosis ?? [])
                    ->where('ugdDtlDtl', '!=', $ugdDtlDtl)
                    ->values()
                    ->toArray();

                // 4. Sync JSON
                $this->syncDiagnosisJson();

                // 5. Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Diagnosa UGD — ' . $ket, 'MR');
            });

            $this->afterSave('Diagnosis berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus diagnosa: ' . $e->getMessage());
        }
    }

    /* ===============================
     | UBAH KATEGORI Primary/Secondary
     | - Validasi accpdx='Y' kalau di-promote ke Primary
     | - Single-Primary invariant: auto-demote Primary lain
     =============================== */
    public function setKategoriDiagnosa($ugdDtlDtl, string $kategori): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat mengubah kategori.');
            return;
        }
        $kategori = in_array($kategori, ['Primary', 'Secondary'], true) ? $kategori : 'Secondary';

        $rows = $this->diagnosis ?? [];
        $targetIndex = null;
        foreach ($rows as $i => $r) {
            if ((int) ($r['ugdDtlDtl'] ?? 0) === (int) $ugdDtlDtl) {
                $targetIndex = $i;
                break;
            }
        }
        if ($targetIndex === null) {
            $this->dispatch('toast', type: 'error', message: 'Diagnosa tidak ditemukan.');
            return;
        }

        if ($kategori === 'Primary') {
            $diagId = $rows[$targetIndex]['diagId'] ?? '';
            $accpdx = DB::table('rsmst_mstdiags')->where('diag_id', $diagId)->value('accpdx');
            if ($accpdx !== 'Y') {
                $code = $rows[$targetIndex]['icdX'] ?? $diagId;
                $this->dispatch('toast', type: 'error', message: "Kode {$code} tidak boleh sebagai diagnosa primer (accpdx='N').");
                $current = $rows[$targetIndex]['kategoriDiagnosa'] ?? 'Secondary';
                $this->dispatch('reset-select-kategori-emr', id: (int) $ugdDtlDtl, value: $current);
                return;
            }
            foreach ($rows as $i => $r) {
                if ($i !== $targetIndex && ($r['kategoriDiagnosa'] ?? '') === 'Primary') {
                    $rows[$i]['kategoriDiagnosa'] = 'Secondary';
                }
            }
        }

        $rows[$targetIndex]['kategoriDiagnosa'] = $kategori;
        // Sort Primary di atas, Secondary di bawah (stable)
        usort($rows, fn($a, $b) => (($a['kategoriDiagnosa'] ?? '') === 'Primary' ? 0 : 1) - (($b['kategoriDiagnosa'] ?? '') === 'Primary' ? 0 : 1));
        $this->diagnosis = array_values($rows);

        $logCode = $rows[$targetIndex]['icdX'] ?? ($rows[$targetIndex]['diagId'] ?? '-');
        try {
            DB::transaction(function () use ($logCode, $kategori) {
                $this->lockUGDRow($this->rjNo);
                $this->syncDiagnosisJson();
                $this->appendAdminLogUGD((int) $this->rjNo, 'Ubah Kategori Diagnosa UGD — ' . $logCode . ' → ' . $kategori, 'MR');
            });
            $this->afterSave('Kategori diagnosa diperbarui.');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal update kategori: ' . $e->getMessage());
        }
    }

    /* ===============================
     | LOV PROSEDUR SELECTED
     =============================== */
    #[On('lov.selected.ugdFormProsedurRm')]
    public function ugdFormProsedurRm(string $target, array $payload): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah prosedur.');
            return;
        }

        $procedureId = $payload['proc_id'] ?? null;
        $procedureDesc = $payload['proc_desc'] ?? '';

        if (!$procedureId) {
            $this->dispatch('toast', type: 'error', message: 'Data prosedur tidak valid.');
            return;
        }

        $this->insertProcedureICD9($procedureId, $procedureDesc);
        $this->procedureId = null;
    }

    protected function insertProcedureICD9(string $procedureId, string $procedureDesc): void
    {
        try {
            DB::transaction(function () use ($procedureId, $procedureDesc) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Tambah ke array lokal
                $this->procedure[] = [
                    'procedureId' => $procedureId,
                    'procedureDesc' => $procedureDesc,
                    'ketProcedure' => 'Keterangan Procedure',
                    'rjNo' => $this->rjNo,
                ];

                // 3. Sync JSON
                $this->syncDiagnosisJson();

                // 4. Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah Prosedur UGD — ' . $procedureId . ' ' . $procedureDesc, 'MR');
            });

            $this->afterSave('Prosedur berhasil ditambahkan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menambah prosedur: ' . $e->getMessage());
        }
    }

    public function removeProcedureICD9Cm(string $procedureId): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus prosedur.');
            return;
        }

        try {
            DB::transaction(function () use ($procedureId) {
                // 1. Lock row dulu
                $this->lockUGDRow($this->rjNo);

                // 2. Cek keberadaan
                $procRow = collect($this->procedure ?? [])->firstWhere('procedureId', $procedureId);
                if (!$procRow) {
                    throw new \RuntimeException("Procedure {$procedureId} tidak ditemukan.");
                }
                $ket = trim($procedureId . ' ' . ($procRow['procedureDesc'] ?? ''));

                // 3. Hapus dari array lokal
                $this->procedure = collect($this->procedure ?? [])
                    ->where('procedureId', '!=', $procedureId)
                    ->values()
                    ->toArray();

                // 4. Sync JSON
                $this->syncDiagnosisJson();

                // 5. Audit log
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Prosedur UGD — ' . $ket, 'MR');
            });

            $this->afterSave('Procedure berhasil dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus procedure: ' . $e->getMessage());
        }
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function afterSave(string $message): void
    {
        $this->incrementVersion('modal-diagnosis-ugd');
        $this->dispatch('refresh-after-ugd.saved');
        $this->dispatch('toast', type: 'success', message: $message);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->diagnosaId = null;
        $this->procedureId = null;
        $this->diagnosis = [];
        $this->procedure = [];
        $this->diagnosisFreeText = '';
        $this->procedureFreeText = '';
        $this->dokumenTermuat = false;
    }
};
?>

<div>
    <div class="flex flex-col w-full" wire:key="{{ $this->renderKey('modal-diagnosis-ugd', [$rjNo ?? 'new']) }}">
        <div class="w-full mx-auto">
            <div
                class="w-full p-4 space-y-6 bg-canvas border border-hairline shadow-sm rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                @if ($dokumenTermuat)
                    <div class="space-y-4">

                        {{-- DIAGNOSIS ICD-10 --}}
                        <x-border-form :title="__('Diagnosis (ICD-10)')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                            <div class="mt-4 space-y-4">

                                <livewire:lov.diagnosa.lov-diagnosa label="Cari Diagnosis" target="ugdFormDiagnosaRm"
                                    :initialDiagnosaId="$diagnosaId ?? null" :disabled="$isFormLocked"
                                    wire:key="lov-diagnosa-ugd-{{ $this->renderKey('modal-diagnosis-ugd') }}"
                                    :blockHeader="false" :blockIm="false" :blockNonPrimary="false" />

                                <div>
                                    <x-input-label value="Free Text Diagnosis" />
                                    <x-textarea wire:model.live="diagnosisFreeText"
                                        placeholder="Masukkan diagnosa free text..." :disabled="$isFormLocked" rows="2"
                                        class="w-full mt-1" />
                                </div>

                            </div>
                        </x-border-form>

                        {{-- List Diagnosa (di luar frame, seperti pola Risiko Jatuh) --}}
                        @if (!empty($diagnosis))
                            <div class="overflow-x-auto rounded-2xl border border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
                                        <table class="min-w-full text-sm">
                                            <thead class="bg-surface-card dark:bg-gray-800">
                                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Diagnosis</th>
                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Kategori</th>
                                                    @if (!$isFormLocked)
                                                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700"></th>
                                                    @endif
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($diagnosis as $index => $diagnosa)
                                                    <tr wire:key="diagnosa-ugd-{{ $diagnosa['ugdDtlDtl'] ?? $index }}"
                                                        class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                                        <td class="px-4 py-3 font-medium text-ink dark:text-white">
                                                            {{ $diagnosa['diagId'] ?? ($diagnosa['icdX'] ?? '') }}
                                                            {{ $diagnosa['diagDesc'] ?? '' }}
                                                        </td>
                                                        <td class="px-4 py-3">
                                                            @php $curKat = $diagnosa['kategoriDiagnosa'] ?? 'Secondary'; @endphp
                                                            <x-select-input x-data
                                                                @reset-select-kategori-emr.window="if ($event.detail.id === {{ (int) ($diagnosa['ugdDtlDtl'] ?? 0) }}) $el.value = $event.detail.value"
                                                                wire:change="setKategoriDiagnosa({{ (int) ($diagnosa['ugdDtlDtl'] ?? 0) }}, $event.target.value)"
                                                                :disabled="$isFormLocked" class="w-32 text-sm">
                                                                <option value="Primary" @selected($curKat === 'Primary')>Primary</option>
                                                                <option value="Secondary" @selected($curKat === 'Secondary')>Secondary</option>
                                                            </x-select-input>
                                                        </td>
                                                        @if (!$isFormLocked)
                                                            <td class="px-4 py-3">
                                                                {{-- Entri tanpa id detail (tak ada padanannya di rstxn_ugddtls) tidak bisa dihapus lewat sini; tombolnya dinonaktifkan, bukan meledak. --}}
                                                                <x-outline-button type="button"
                                                                    wire:click="removeDiagnosaICD10({{ (int) ($diagnosa['ugdDtlDtl'] ?? 0) }})"
                                                                    :disabled="empty($diagnosa['ugdDtlDtl'])"
                                                                    wire:confirm="Yakin ingin menghapus diagnosa ini?"
                                                                    wire:loading.attr="disabled"
                                                                    class="!text-red-600 !bg-red-50 !border-red-200 hover:!bg-red-100 hover:!text-red-700 hover:!border-red-300 dark:!text-red-400 dark:!bg-red-900/20 dark:!border-red-800/30 dark:hover:!bg-red-900/30 dark:hover:!text-red-300"
                                                                    title="Hapus">
                                                                    <svg class="w-5 h-5" fill="none"
                                                                        stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path stroke-linecap="round"
                                                                            stroke-linejoin="round" stroke-width="2"
                                                                            d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                                    </svg>
                                                                </x-outline-button>
                                                            </td>
                                                        @endif
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                        @else
                            <p class="text-sm text-center text-muted-soft py-6">Belum ada diagnosa.</p>
                        @endif

                        {{-- PROCEDURE ICD-9-CM --}}
                        <x-border-form :title="__('Procedure (ICD-9-CM)')" :align="__('start')" :bgcolor="__('bg-surface-soft')">
                            <div class="mt-4 space-y-4">

                                <livewire:lov.procedure.lov-procedure label="Cari Prosedur"
                                    target="ugdFormProsedurRm" :initialProcedureId="$procedureId ?? null" :disabled="$isFormLocked"
                                    wire:key="lov-procedure-ugd-{{ $this->renderKey('modal-diagnosis-ugd') }}" />

                                <div>
                                    <x-input-label value="Free Text Procedure" />
                                    <x-textarea wire:model.live="procedureFreeText"
                                        placeholder="Masukkan procedure free text..." :disabled="$isFormLocked" rows="2"
                                        class="w-full mt-1" />
                                </div>

                            </div>
                        </x-border-form>

                        {{-- List Procedure (di luar frame, seperti pola Risiko Jatuh) --}}
                        @if (!empty($procedure))
                            <div class="overflow-x-auto rounded-2xl border border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
                                        <table class="min-w-full text-sm">
                                            <thead class="bg-surface-card dark:bg-gray-800">
                                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                                    <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Procedure</th>
                                                    @if (!$isFormLocked)
                                                        <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700"></th>
                                                    @endif
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($procedure as $index => $procedure)
                                                    <tr wire:key="procedure-ugd-{{ $procedure['procedureId'] }}"
                                                        class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                                        <td class="px-4 py-3 font-medium text-ink dark:text-white">
                                                            {{ $procedure['procedureId'] ?? '' }}
                                                            {{ $procedure['procedureDesc'] ?? '' }}
                                                        </td>
                                                        @if (!$isFormLocked)
                                                            <td class="px-4 py-3">
                                                                <x-outline-button type="button"
                                                                    wire:click="removeProcedureICD9Cm('{{ $procedure['procedureId'] }}')"
                                                                    wire:confirm="Yakin ingin menghapus procedure {{ $procedure['procedureId'] }}?"
                                                                    wire:loading.attr="disabled"
                                                                    class="!text-red-600 !bg-red-50 !border-red-200 hover:!bg-red-100 hover:!text-red-700 hover:!border-red-300 dark:!text-red-400 dark:!bg-red-900/20 dark:!border-red-800/30 dark:hover:!bg-red-900/30 dark:hover:!text-red-300"
                                                                    title="Hapus">
                                                                    <svg class="w-5 h-5" fill="none"
                                                                        stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path stroke-linecap="round"
                                                                            stroke-linejoin="round" stroke-width="2"
                                                                            d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                                    </svg>
                                                                </x-outline-button>
                                                            </td>
                                                        @endif
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                        @else
                            <p class="text-sm text-center text-muted-soft py-6">Belum ada procedure.</p>
                        @endif

                    </div>
                @else
                    <div class="flex flex-col items-center justify-center py-24 text-gray-300 dark:text-gray-600">
                        <svg class="w-12 h-12 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                        </svg>
                        <p class="text-base font-medium">Data UGD belum dimuat</p>
                    </div>
                @endif

            </div>
        </div>
    </div>
</div>

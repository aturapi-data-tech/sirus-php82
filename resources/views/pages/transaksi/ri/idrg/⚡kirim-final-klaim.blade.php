<?php
// resources/views/pages/transaksi/ri/idrg/kirim-final-klaim.blade.php
// Step 14: Final Klaim + Edit Ulang Klaim.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\IDRG\iDrgTrait;

new class extends Component {
    use EmrRITrait, iDrgTrait;

    public ?string $riHdrNo = null;
    public bool $inacbgFinal = false;
    public bool $klaimFinal = false;
    public ?string $klaimFinalAt = null;
    public ?string $coderNik = null;

    public function mount(?string $riHdrNo = null): void
    {
        $this->riHdrNo = $riHdrNo;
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
        $idrg = $data['idrg'] ?? [];
        $this->inacbgFinal = !empty($idrg['inacbgFinal']);
        $this->klaimFinal = !empty($idrg['klaimFinal']);
        $this->klaimFinalAt = $idrg['klaimFinalAt'] ?? null;
        $this->coderNik = $idrg['coderNik'] ?? null;
    }

    #[Authorize('idrg.kirim')]
    public function final(): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        try {
            $data = $this->findDataRI($this->riHdrNo);
            $idrg = $data['idrg'] ?? [];
            $nomorSep = $idrg['nomorSep'] ?? null;
            if (empty($nomorSep)) {
                $this->dispatch('toast', type: 'error', message: 'Klaim belum dibuat.');
                return;
            }
            // Kriteria 20
            if (empty($idrg['inacbgFinal'])) {
                $this->dispatch('toast', type: 'error', message: 'INACBG harus final terlebih dahulu.');
                return;
            }

            $coderNik = (string) (auth()->user()->emp_id ?? '');
            if (empty($coderNik)) {
                $this->dispatch('toast', type: 'error', message: 'User aktif tidak punya emp_id. Hubungi admin untuk set Karyawan di profil user.');
                return;
            }

            $res = $this->finalClaim($nomorSep, $coderNik)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Final Klaim'));
                return;
            }

            $idrg['klaimFinal'] = true;
            $idrg['klaimFinalAt'] = now()->toIso8601String();
            $idrg['coderNik'] = $coderNik;
            $this->saveResult($idrg);
            $this->dispatch('toast', type: 'success', message: 'Klaim final.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Final klaim gagal: ' . $e->getMessage());
        }
    }

    #[Authorize('idrg.kirim')]
    public function reedit(): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        try {
            $data = $this->findDataRI($this->riHdrNo);
            $idrg = $data['idrg'] ?? [];
            $nomorSep = $idrg['nomorSep'] ?? null;
            if (empty($nomorSep)) {
                $this->dispatch('toast', type: 'error', message: 'Klaim belum dibuat.');
                return;
            }

            $res = $this->reeditClaim($nomorSep)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Edit Ulang Klaim'));
                return;
            }

            $idrg['klaimFinal'] = false;
            $idrg['klaimFinalAt'] = null;
            $this->saveResult($idrg);
            $this->dispatch('toast', type: 'success', message: 'Klaim dibuka untuk edit ulang.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Re-edit klaim gagal: ' . $e->getMessage());
        }
    }

    private function saveResult(array $idrg): void
    {
        DB::transaction(function () use ($idrg) {
            $this->lockRIRow($this->riHdrNo);
            $data = $this->findDataRI($this->riHdrNo);
            $data['idrg'] = $idrg;
            $this->updateJsonRI($this->riHdrNo, $data);
        });
        $this->dispatch('idrg-section-changed-ri', riHdrNo: (string) $this->riHdrNo);
    }
};
?>

<div class="flex items-center justify-between p-4 bg-canvas border border-hairline shadow-sm rounded-xl dark:bg-gray-900 dark:border-gray-700">
    <div class="flex items-center gap-3">
        <div
            class="flex items-center justify-center w-8 h-8 rounded-full {{ $klaimFinal ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500' }}">
            <span class="text-sm font-bold">15</span>
        </div>
        <div>
            <div class="font-semibold text-ink dark:text-gray-100">Final Klaim</div>
            <div class="text-sm text-muted dark:text-gray-400">
                @if ($klaimFinal && $klaimFinalAt)
                    Final pada <span class="font-mono">{{ $klaimFinalAt }}</span>
                    @if ($coderNik)
                        — coder: <span class="font-mono">{{ $coderNik }}</span>
                    @endif
                @else
                    claim_final (coder_nik = emp_id user aktif).
                @endif
            </div>
        </div>
    </div>
    <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
        @if ($klaimFinal)
            <button type="button" wire:click="reedit" wire:loading.attr="disabled"
                wire:confirm="Buka kembali finalisasi klaim untuk edit?"
                class="px-3 py-1.5 text-sm font-medium text-amber-700 bg-amber-50 rounded-lg hover:bg-amber-100 disabled:opacity-50 dark:bg-amber-900/20 dark:text-amber-400 dark:hover:bg-amber-900/30">
                <span wire:loading.remove wire:target="reedit">↶ Edit Ulang Klaim</span>
                <span wire:loading wire:target="reedit"><x-loading />...</span>
            </button>
        @endif
        <x-primary-button type="button" wire:click="final" wire:loading.attr="disabled"
            :disabled="!$inacbgFinal || $klaimFinal"
            class="min-w-[160px] {{ $klaimFinal ? '!bg-emerald-600 hover:!bg-emerald-700' : '!bg-brand hover:!bg-brand/90' }}">
            <span wire:loading.remove wire:target="final" class="inline-flex items-center gap-2"><x-ikon nama="setujui" /> {{ $klaimFinal ? 'Selesai ✓' : 'Final Klaim' }}</span>
            <span wire:loading wire:target="final"><x-loading />...</span>
        </x-primary-button>
    </div>
</div>

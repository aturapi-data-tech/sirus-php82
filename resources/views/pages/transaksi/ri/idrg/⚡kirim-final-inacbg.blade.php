<?php
// resources/views/pages/transaksi/ri/idrg/kirim-final-inacbg.blade.php
// Step 13: Final INACBG + Edit Ulang INACBG.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\IDRG\iDrgTrait;

new class extends Component {
    use EmrRITrait, iDrgTrait;

    public ?string $riHdrNo = null;
    public bool $idrgFinal = false;
    public bool $inacbgFinal = false;
    public ?string $inacbgFinalAt = null;
    public bool $inacbgUngroupable = false;
    public bool $hasStage1 = false;
    public bool $klaimFinal = false;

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
        $this->idrgFinal = !empty($idrg['idrgFinal']);
        $this->inacbgFinal = !empty($idrg['inacbgFinal']);
        $this->inacbgFinalAt = $idrg['inacbgFinalAt'] ?? null;
        $this->inacbgUngroupable = !empty($idrg['inacbgUngroupable']);
        $this->hasStage1 = !empty($idrg['inacbgStage1']);
        $this->klaimFinal = !empty($idrg['klaimFinal']);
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
            if (!empty($idrg['inacbgUngroupable'])) {
                $this->dispatch('toast', type: 'error', message: 'Tidak bisa final: INACBG masih ungroupable.');
                return;
            }

            $res = $this->finalInacbg($nomorSep)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Final INACBG'));
                return;
            }

            $idrg['inacbgFinal'] = true;
            $idrg['inacbgFinalAt'] = now()->toIso8601String();
            $this->saveResult($idrg);
            $this->dispatch('toast', type: 'success', message: 'INACBG final.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Final INACBG gagal: ' . $e->getMessage());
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

            $res = $this->reeditInacbg($nomorSep)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Edit Ulang INACBG'));
                return;
            }

            $idrg['inacbgFinal'] = false;
            $idrg['inacbgFinalAt'] = null;
            // Clear hasil grouping INACBG (stale) — user wajib re-group setelah edit coding.
            // Card step 11-12 auto-hidden karena @if (!empty($inacbgStage1))/(!empty($stage2)).
            $idrg['inacbgStage1'] = [];
            $idrg['inacbgStage2'] = [];
            $idrg['inacbgUngroupable'] = false;
            $this->saveResult($idrg);
            $this->dispatch('toast', type: 'success', message: 'INACBG dibuka untuk edit ulang. Hasil grouping di-clear, silakan re-group setelah edit coding.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Re-edit INACBG gagal: ' . $e->getMessage());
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
            class="flex items-center justify-center w-8 h-8 rounded-full {{ $inacbgFinal ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500' }}">
            <span class="text-sm font-bold">14</span>
        </div>
        <div>
            <div class="font-semibold text-ink dark:text-gray-100">Final INACBG</div>
            <div class="text-sm text-muted dark:text-gray-400">
                @if ($inacbgUngroupable)
                    <span class="text-error dark:text-rose-400">Ungroupable — tidak bisa final.</span>
                @elseif ($inacbgFinal && $inacbgFinalAt)
                    Final pada <span class="font-mono">{{ $inacbgFinalAt }}</span>
                @else
                    Finalisasi coding INACBG.
                @endif
            </div>
        </div>
    </div>
    <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
        @if ($inacbgFinal && !$klaimFinal)
            <button type="button" wire:click="reedit" wire:loading.attr="disabled"
                wire:confirm="Buka kembali INACBG untuk edit ulang?"
                class="px-3 py-1.5 text-sm font-medium text-amber-700 bg-amber-50 rounded-lg hover:bg-amber-100 disabled:opacity-50 dark:bg-amber-900/20 dark:text-amber-400 dark:hover:bg-amber-900/30">
                <span wire:loading.remove wire:target="reedit">↶ Edit Ulang INACBG</span>
                <span wire:loading wire:target="reedit"><x-loading />...</span>
            </button>
        @endif
        <x-primary-button type="button" wire:click="final" wire:loading.attr="disabled"
            :disabled="!$idrgFinal || $inacbgUngroupable || $inacbgFinal || !$hasStage1"
            class="min-w-[160px] {{ $inacbgFinal ? '!bg-emerald-600 hover:!bg-emerald-700' : '!bg-brand hover:!bg-brand/90' }}">
            <span wire:loading.remove wire:target="final" class="inline-flex items-center gap-2"><x-ikon nama="setujui" /> {{ $inacbgFinal ? 'Selesai ✓' : 'Final INACBG' }}</span>
            <span wire:loading wire:target="final"><x-loading />...</span>
        </x-primary-button>
    </div>
</div>

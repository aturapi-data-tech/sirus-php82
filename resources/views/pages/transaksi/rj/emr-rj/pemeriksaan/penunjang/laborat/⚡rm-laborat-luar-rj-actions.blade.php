<?php
// resources/views/pages/transaksi/rj/emr-rj/pemeriksaan/penunjang/laborat/rm-laborat-luar-rj-actions.blade.php

use Livewire\Component;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;

new class extends Component {
    use WithRenderVersioningTrait, EmrRJTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['lab-luar-order-modal'];

    public string $rjNo = '';
    public bool $disabled = false;

    public array $form = [
        'namaPemeriksaan' => '',
        'catatanKlinis' => '',
    ];

    public function mount(string $rjNo = '', bool $disabled = false): void
    {
        $this->rjNo = $rjNo;
        $this->disabled = $disabled;
        $this->registerAreas($this->renderAreas);
    }

    public function openModal(): void
    {
        if ($this->disabled) {
            return;
        }

        if ($this->checkRJStatus($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, tidak dapat menambah order.');
            return;
        }

        $this->resetForm();
        $this->incrementVersion('lab-luar-order-modal');
        $this->dispatch('open-modal', name: "lab-luar-order-rj-{$this->rjNo}");
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: "lab-luar-order-rj-{$this->rjNo}");
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->form = [
            'namaPemeriksaan' => '',
            'catatanKlinis' => '',
        ];
        $this->resetValidation();
    }

    protected function rules(): array
    {
        return [
            'form.namaPemeriksaan' => 'bail|required|string|max:500',
            'form.catatanKlinis' => 'nullable|string|max:1000',
        ];
    }

    protected function messages(): array
    {
        return [
            'form.namaPemeriksaan.required' => ':attribute wajib diisi.',
            'form.namaPemeriksaan.max' => ':attribute maksimal :max karakter.',
            'form.catatanKlinis.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.namaPemeriksaan' => 'Nama pemeriksaan',
            'form.catatanKlinis' => 'Catatan klinis',
        ];
    }

    public function kirimOrderLabLuar(): void
    {
        $this->validate();

        if ($this->checkRJStatus($this->rjNo)) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, tidak dapat menambah order.');
            return;
        }

        $rjData = DB::table('rstxn_rjhdrs')->select('reg_no', 'dr_id')->where('rj_no', $this->rjNo)->first();
        if (!$rjData) {
            $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan.');
            return;
        }

        try {
            DB::transaction(function () use ($rjData) {
                $this->lockRJRow($this->rjNo);

                $now = Carbon::now(config('app.timezone'));
                $nowStr = $now->format('d/m/Y H:i:s');

                // Insert lbtxn_checkuphdrs (pola sama dengan kirim lab internal)
                $checkupNo = DB::scalar('SELECT NVL(MAX(TO_NUMBER(checkup_no)) + 1, 1) FROM lbtxn_checkuphdrs');

                DB::table('lbtxn_checkuphdrs')->insert([
                    'checkup_no' => $checkupNo,
                    'reg_no' => $rjData->reg_no,
                    'dr_id' => $rjData->dr_id,
                    'checkup_date' => DB::raw("TO_DATE('{$nowStr}','dd/mm/yyyy hh24:mi:ss')"),
                    'status_rjri' => 'RJ',
                    'checkup_status' => 'P',
                    'ref_no' => $this->rjNo,
                ]);

                $desc = trim($this->form['namaPemeriksaan']);

                $laboutDtl = DB::scalar('SELECT NVL(MAX(labout_dtl) + 1, 1) FROM lbtxn_checkupoutdtls');

                DB::table('lbtxn_checkupoutdtls')->insert([
                    'labout_dtl' => $laboutDtl,
                    'checkup_no' => $checkupNo,
                    'labout_desc' => $desc,
                    'labout_price' => null,
                    'labout_result' => $this->form['catatanKlinis'] ? trim($this->form['catatanKlinis']) : null,
                    'labout_normal' => null,
                ]);

                $this->appendAdminLogRJ((int) $this->rjNo, 'Order Lab Luar — ' . $desc, 'MR');
            });

            $this->dispatch('lab-luar-rj.updated');
            $this->dispatch('toast', type: 'success', message: 'Order Laboratorium Luar berhasil dikirim.');
            $this->closeModal();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengirim: ' . $e->getMessage());
        }
    }
};
?>

<div>
    <div class="flex items-center gap-3 mb-3">
        <x-primary-button type="button" class="shrink-0" wire:click="openModal" wire:loading.attr="disabled" wire:target="openModal"
            :disabled="$disabled">
            <span wire:loading.remove wire:target="openModal" class="flex items-center gap-1.5">
                <x-ikon nama="tambah" />
                Order Laboratorium Luar
            </span>
            <span wire:loading wire:target="openModal" class="flex items-center gap-1.5">
                <x-loading /> Memuat...
            </span>
        </x-primary-button>
        <p class="flex-1 min-w-0 text-sm leading-snug text-muted dark:text-gray-400">Catat pemeriksaan yang dikirim ke laboratorium di luar RS.</p>
    </div>

    <x-modal name="lab-luar-order-rj-{{ $rjNo }}" size="2xl" focusable>
        <div wire:key="{{ $this->renderKey('lab-luar-order-modal', [$rjNo ?: 'empty']) }}">

            <x-modul-dokumen.header judul="Order Pemeriksaan Laboratorium Luar" ikon="M9 17v-2a4 4 0 014-4h4M5 7h14M5 11h6m-6 4h6m-6 4h6">
                No. RJ: <span class="font-mono font-medium">{{ $rjNo }}</span>
            </x-modul-dokumen.header>

            <div class="px-6 py-5 space-y-4">
                <div>
                    <x-input-label for="form-namaPemeriksaan" value="Nama Pemeriksaan" required />
                    <x-text-input wire:model.defer="form.namaPemeriksaan" id="form-namaPemeriksaan"
                        class="block w-full mt-1"
                        placeholder="contoh: PCR Covid-19 di PRODIA, BTA, Histopatologi"
                        :error="$errors->has('form.namaPemeriksaan')" />
                    @error('form.namaPemeriksaan')
                        <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <x-input-label for="form-catatanKlinis" value="Catatan Klinis (opsional)" />
                    <textarea wire:model.defer="form.catatanKlinis" id="form-catatanKlinis" rows="3"
                        placeholder="indikasi pemeriksaan / diagnosis kerja / catatan untuk lab"
                        class="block w-full mt-1 text-base border-gray-300 rounded-md shadow-sm focus:border-brand-green focus:ring-brand-green dark:bg-gray-800 dark:border-gray-600 dark:text-gray-100"></textarea>
                    @error('form.catatanKlinis')
                        <p class="mt-1 text-sm text-red-500">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 px-6 py-3 border-t border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-900/40">
                <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Batal</x-secondary-button>
                <x-primary-button type="button" wire:click="kirimOrderLabLuar" wire:loading.attr="disabled"
                    wire:target="kirimOrderLabLuar">
                    <span wire:loading.remove wire:target="kirimOrderLabLuar" class="inline-flex items-center gap-2"><x-ikon nama="kirim" /> Kirim Order</span>
                    <span wire:loading wire:target="kirimOrderLabLuar" class="flex items-center gap-1.5">
                        <x-loading /> Mengirim...
                    </span>
                </x-primary-button>
            </div>
        </div>
    </x-modal>
</div>

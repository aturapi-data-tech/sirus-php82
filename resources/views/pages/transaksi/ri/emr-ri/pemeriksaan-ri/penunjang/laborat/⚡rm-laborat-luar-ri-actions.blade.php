<?php
// resources/views/pages/transaksi/ri/emr-ri/pemeriksaan-ri/penunjang/laborat/rm-laborat-luar-ri-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Support\OracleLob;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Http\Traits\Txn\Ri\EmrRITrait;

new class extends Component {
    use WithRenderVersioningTrait, EmrRITrait, WithValidationToastTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['lab-luar-order-modal'];

    public ?string $riHdrNo = null;
    public bool $disabled = false;

    public array $form = [
        'drId' => '',
        'namaPemeriksaan' => '',
        'catatanKlinis' => '',
    ];

    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo;
        $this->disabled = $disabled;
        $this->registerAreas($this->renderAreas);
    }

    public function openModal(): void
    {
        if ($this->disabled || empty($this->riHdrNo)) {
            return;
        }

        if ($this->checkRIStatus($this->riHdrNo)) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, tidak dapat menambah order.');
            return;
        }

        $this->resetForm();
        $this->incrementVersion('lab-luar-order-modal');
        $this->dispatch('open-modal', name: "lab-luar-order-ri-{$this->riHdrNo}");
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: "lab-luar-order-ri-{$this->riHdrNo}");
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->form = [
            'drId' => '',
            'namaPemeriksaan' => '',
            'catatanKlinis' => '',
        ];
        $this->resetValidation();
    }

    /*
     | Daftar dokter terkait kunjungan RI ini, sebagai LOV picker dokter pengirim.
     | Sumber: DPJP (rstxn_rihdrs.dr_id) ∪ visite (rstxn_rivisits) ∪ jasa (rstxn_riactdocs)
     |         ∪ leveling dokter (EMR JSON pengkajianAwalPasienRawatInap.levelingDokter).
     | Distinct, di-JOIN ke rsmst_doctors yang aktif.
     */
    #[Computed]
    public function relatedDoctors()
    {
        if (empty($this->riHdrNo)) {
            return collect();
        }

        $drIds = collect()
            ->merge(DB::table('rstxn_rihdrs')->where('rihdr_no', $this->riHdrNo)->pluck('dr_id'))
            ->merge(DB::table('rstxn_rivisits')->where('rihdr_no', $this->riHdrNo)->pluck('dr_id'))
            ->merge(DB::table('rstxn_riactdocs')->where('rihdr_no', $this->riHdrNo)->pluck('dr_id'))
            ->merge($this->levelingDokterIds())
            ->filter(fn($id) => filled($id))
            ->map(fn($id) => (string) $id)
            ->unique()
            ->values();

        if ($drIds->isEmpty()) {
            return collect();
        }

        return DB::table('rsmst_doctors as d')
            ->whereIn('d.dr_id', $drIds->all())
            ->where('d.active_status', '1')
            ->select('d.dr_id', 'd.dr_name')
            ->distinct()
            ->orderBy('d.dr_name')
            ->get();
    }

    /*
     | dr_id leveling dokter DPJP dari EMR JSON (pengkajian awal RI). CLOB dibaca via OracleLob
     | (tahan snapshot-too-old); Oracle tak support JSON_VALUE → json_decode di PHP.
     */
    private function levelingDokterIds(): array
    {
        $row = DB::table('rstxn_rihdrs')
            ->select('datadaftarri_json')
            ->where('rihdr_no', $this->riHdrNo)
            ->first();

        if (!$row) {
            return [];
        }

        try {
            $jsonRaw = OracleLob::read($row->datadaftarri_json ?? null, 'rstxn_rihdrs', 'rihdr_no', $this->riHdrNo, 'datadaftarri_json');
            $data = $jsonRaw !== '' ? json_decode($jsonRaw, true) : null;
        } catch (\Throwable) {
            return [];
        }

        return collect($data['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [])
            ->pluck('drId')
            ->all();
    }

    protected function rules(): array
    {
        return [
            'form.drId' => 'bail|required',
            'form.namaPemeriksaan' => 'bail|required|string|max:500',
            'form.catatanKlinis' => 'nullable|string|max:1000',
        ];
    }

    protected function messages(): array
    {
        return [
            'form.drId.required' => ':attribute wajib dipilih.',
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
            'form.drId' => 'Dokter pengirim',
        ];
    }

    public function kirimOrderLabLuar(): void
    {
        $this->validateWithToast();

        if ($this->checkRIStatus($this->riHdrNo)) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, tidak dapat menambah order.');
            return;
        }

        $riData = DB::table('rstxn_rihdrs')->select('reg_no')->where('rihdr_no', $this->riHdrNo)->first();
        if (!$riData) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        try {
            DB::transaction(function () use ($riData) {
                $now = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

                $checkupNo = DB::scalar('SELECT NVL(MAX(TO_NUMBER(checkup_no)) + 1, 1) FROM lbtxn_checkuphdrs');

                DB::table('lbtxn_checkuphdrs')->insert([
                    'checkup_no' => $checkupNo,
                    'reg_no' => $riData->reg_no,
                    'dr_id' => $this->form['drId'],
                    'checkup_date' => DB::raw("TO_DATE('{$now}','dd/mm/yyyy hh24:mi:ss')"),
                    'status_rjri' => 'RI',
                    'checkup_status' => 'P',
                    'ref_no' => $this->riHdrNo,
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

                $this->appendAdminLogRI((int) $this->riHdrNo, 'Order Lab Luar — ' . $desc, 'MR');
            });

            $this->dispatch('lab-luar-ri.updated');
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

    <x-modal name="lab-luar-order-ri-{{ $riHdrNo }}" size="2xl" focusable>
        <div wire:key="{{ $this->renderKey('lab-luar-order-modal', [$riHdrNo ?: 'empty']) }}">

            <x-modul-dokumen.header judul="Order Pemeriksaan Laboratorium Luar" ikon="M9 17v-2a4 4 0 014-4h4M5 7h14M5 11h6m-6 4h6m-6 4h6">
                No. RI: <span class="font-mono font-medium">{{ $riHdrNo }}</span>
            </x-modul-dokumen.header>

            <div class="px-6 py-5 space-y-4">
                <div>
                    <x-input-label for="form-drId" value="Dokter Pengirim" required />
                    <select wire:model.defer="form.drId" id="form-drId"
                        class="block w-full mt-1 text-sm border-gray-300 rounded-md shadow-sm focus:border-brand-green focus:ring-brand-green dark:bg-gray-800 dark:border-gray-600">
                        <option value="">— Pilih dokter pengirim —</option>
                        @foreach ($this->relatedDoctors as $dr)
                            <option value="{{ $dr->dr_id }}">{{ $dr->dr_name }}</option>
                        @endforeach
                    </select>
                    @error('form.drId')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                    <p class="mt-1 text-xs text-muted">Dokter terkait kunjungan ini (DPJP / visite / jasa).</p>
                </div>

                <div>
                    <x-input-label for="form-namaPemeriksaan" value="Nama Pemeriksaan" required />
                    <x-text-input wire:model.defer="form.namaPemeriksaan" id="form-namaPemeriksaan"
                        class="block w-full mt-1"
                        placeholder="contoh: PCR Covid-19 di PRODIA, BTA, Histopatologi"
                        :error="$errors->has('form.namaPemeriksaan')" />
                    @error('form.namaPemeriksaan')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <x-input-label for="form-catatanKlinis" value="Catatan Klinis (opsional)" />
                    <textarea wire:model.defer="form.catatanKlinis" id="form-catatanKlinis" rows="3"
                        placeholder="indikasi pemeriksaan / diagnosis kerja / catatan untuk lab"
                        class="block w-full mt-1 text-sm border-gray-300 rounded-md shadow-sm focus:border-brand-green focus:ring-brand-green dark:bg-gray-800 dark:border-gray-600 dark:text-gray-100"></textarea>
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

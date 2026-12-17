<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Database\QueryException;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    /* Satu modal dipakai dua mode: entri baru & koreksi baris terpilih. */
    #[Locked]
    public ?string $editingNo = null;

    public array $formEntry = [
        'accId' => '',
        'accName' => '',
        'accIdKas' => '',
        'accNameKas' => '',
        'tucashkDate' => '',
        'shift' => '',
        'tucashkDesc' => '',
        'tucashkNominal' => '',
    ];

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
        $this->isiTanggalDanShiftSekarang();
    }

    /* ===============================
     | LOV
     =============================== */
    #[On('lov.selected.akun-co-tu')]
    public function onAkunCoSelected(string $target, ?array $payload): void
    {
        $this->formEntry['accId'] = $payload['acc_id'] ?? '';
        $this->formEntry['accName'] = $payload['acc_name'] ?? '';
        $this->dispatch('focus-input-ket-co');
    }

    #[On('lov.selected.akun-kas-tu-co')]
    public function onAkunKasSelected(string $target, ?array $payload): void
    {
        $this->formEntry['accIdKas'] = $payload['acc_id'] ?? '';
        $this->formEntry['accNameKas'] = $payload['acc_name'] ?? '';
        $this->dispatch('focus-btn-simpan-co');
    }

    /* ===============================
     | VALIDASI
     =============================== */
    protected function rules(): array
    {
        return [
            'formEntry.accId' => 'bail|required|string',
            'formEntry.accIdKas' => 'bail|required|string',
            'formEntry.tucashkDate' => 'bail|required|date_format:d/m/Y H:i:s',
            'formEntry.shift' => 'bail|required|in:1,2,3',
            'formEntry.tucashkDesc' => 'bail|required|string|min:3|max:100',
            'formEntry.tucashkNominal' => 'bail|required|integer|min:1',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntry.accId.required' => ':attribute wajib dipilih.',
            'formEntry.accIdKas.required' => ':attribute wajib dipilih.',
            'formEntry.tucashkDate.required' => ':attribute wajib diisi.',
            'formEntry.tucashkDate.date_format' => 'Format tanggal harus dd/mm/yyyy hh:mm:ss.',
            'formEntry.shift.required' => ':attribute wajib dipilih.',
            'formEntry.shift.in' => ':attribute harus 1, 2, atau 3.',
            'formEntry.tucashkDesc.required' => ':attribute wajib diisi.',
            'formEntry.tucashkDesc.min' => ':attribute minimal 3 karakter.',
            'formEntry.tucashkDesc.max' => ':attribute maksimal 100 karakter.',
            'formEntry.tucashkNominal.required' => ':attribute wajib diisi.',
            'formEntry.tucashkNominal.integer' => ':attribute harus berupa angka.',
            'formEntry.tucashkNominal.min' => ':attribute minimal Rp 1.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntry.accId' => 'Akun pengeluaran',
            'formEntry.accIdKas' => 'Akun kas',
            'formEntry.tucashkDate' => 'Tanggal',
            'formEntry.shift' => 'Shift',
            'formEntry.tucashkDesc' => 'Keterangan',
            'formEntry.tucashkNominal' => 'Nominal',
        ];
    }

    /* ===============================
     | GUARD — akun kas & identitas petugas
     =============================== */
    protected function akunKasBelumTerdaftar(): bool
    {
        return DB::table('acmst_accounts as a')
            ->join('acmst_kases as b', 'a.acc_id', '=', 'b.acc_id')
            ->whereIn('a.acc_id', function ($q) {
                $q->select('acc_id')->from('user_kas')->where('user_id', auth()->id());
            })
            ->count() === 0;
    }

    protected function shiftSekarang(): string
    {
        $shift = DB::table('rstxn_shiftctls')
            ->select('shift')
            ->whereNotNull('shift_start')
            ->whereNotNull('shift_end')
            ->whereRaw('? BETWEEN shift_start AND shift_end', [Carbon::now()->format('H:i:s')])
            ->first();

        return (string) ($shift?->shift ?? 1);
    }

    /** Default entri baru: tanggal & shift dari jam sekarang — shift tetap bisa dipilih manual. */
    protected function isiTanggalDanShiftSekarang(): void
    {
        $this->formEntry['tucashkDate'] = Carbon::now()->format('d/m/Y H:i:s');
        $this->formEntry['shift'] = $this->shiftSekarang();
    }

    /** Kembalikan emp_id petugas, atau null bila profil user belum lengkap. */
    protected function petugasSiap(): ?string
    {
        if ($this->akunKasBelumTerdaftar()) {
            $this->dispatch('toast', type: 'error', message: 'Akun kas Anda belum terkonfigurasi. Hubungi administrator.');
            return null;
        }

        $empId = auth()->user()->emp_id ?? null;
        if (!$empId) {
            $this->dispatch('toast', type: 'error', message: 'EMP ID belum diisi di profil user. Hubungi administrator.');
            return null;
        }

        return (string) $empId;
    }

    /** Koreksi transaksi kas TU: manager ke atas saja (Gate kasTu.koreksi), apa pun statusnya. */
    protected function bolehKoreksi(): bool
    {
        return (bool) auth()->user()?->can('kasTu.koreksi');
    }

    /* ===============================
     | BUKA / TUTUP MODAL
     =============================== */
    #[On('pengeluaran-kas.openCreate')]
    public function openCreate(): void
    {
        $this->editingNo = null;
        $this->reset(['formEntry']);
        $this->isiTanggalDanShiftSekarang();
        $this->resetValidation();
        $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'pengeluaran-kas-tu-actions');
        $this->dispatch('focus-input-tanggal-co');
    }

    public function closeModal(): void
    {
        $this->editingNo = null;
        $this->reset(['formEntry']);
        $this->isiTanggalDanShiftSekarang();
        $this->resetValidation();
        $this->resetVersion();

        $this->dispatch('close-modal', name: 'pengeluaran-kas-tu-actions');
    }

    /* ===============================
     | SIMPAN — Enter di kolom Nominal
     =============================== */
    public function simpan(): void
    {
        // Entri baru butuh hak Tambah; koreksi dijaga kasTu.koreksi di simpanKoreksi().
        if (!$this->editingNo) {
            Gate::authorize('keuangan.pengeluaran-kas-tu.tambah');
        }

        $this->validate();

        $empId = $this->petugasSiap();
        if (!$empId) {
            return;
        }

        if ($this->editingNo) {
            $this->simpanKoreksi($empId);
            return;
        }

        // Shift dari isian form (default jam sekarang saat entri baru, nilai tersimpan saat koreksi).
        $shift = $this->formEntry['shift'];
        $tanggal = $this->formEntry['tucashkDate'];

        try {
            DB::transaction(function () use ($empId, $shift, $tanggal) {
                $nextNo = DB::selectOne('SELECT tucashk_seq.NEXTVAL AS val FROM dual')->val;

                DB::table('rstxn_tucashks')->insert([
                    'tucashk_no' => $nextNo,
                    'tucashk_date' => DB::raw("to_date('{$tanggal}','dd/mm/yyyy hh24:mi:ss')"),
                    'tucashk_desc' => $this->formEntry['tucashkDesc'],
                    'tucashk_nominal' => (int) $this->formEntry['tucashkNominal'],
                    'acc_id' => $this->formEntry['accId'],
                    'acc_id_kas' => $this->formEntry['accIdKas'],
                    'emp_id' => $empId,
                    'shift' => $shift,
                    'tucashk_status' => 'L',
                ]);
            });

            $this->lanjutEntriBerikutnya();
            $this->dispatch('pengeluaran-kas.saved');
            $this->dispatch('toast', type: 'success', message: 'Pengeluaran kas berhasil disimpan.');
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    protected function simpanKoreksi(string $empId): void
    {
        $row = DB::table('rstxn_tucashks')->where('tucashk_no', $this->editingNo)->first();

        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data tidak ditemukan / sudah dihapus.');
            $this->closeModal();
            return;
        }

        if (!$this->bolehKoreksi()) {
            $this->dispatch('toast', type: 'warning', message: 'Anda tidak memiliki akses untuk mengoreksi transaksi kas.');
            $this->closeModal();
            return;
        }

        // Shift dari isian form (default jam sekarang saat entri baru, nilai tersimpan saat koreksi).
        $shift = $this->formEntry['shift'];
        $tanggal = $this->formEntry['tucashkDate'];

        try {
            DB::transaction(function () use ($empId, $shift, $tanggal) {
                DB::table('rstxn_tucashks')
                    ->where('tucashk_no', $this->editingNo)
                    ->update([
                        'tucashk_date' => DB::raw("to_date('{$tanggal}','dd/mm/yyyy hh24:mi:ss')"),
                        'tucashk_desc' => $this->formEntry['tucashkDesc'],
                        'tucashk_nominal' => (int) $this->formEntry['tucashkNominal'],
                        'acc_id' => $this->formEntry['accId'],
                        'acc_id_kas' => $this->formEntry['accIdKas'],
                        'emp_id' => $empId,
                        'shift' => $shift,
                        'tucashk_status' => 'L',
                    ]);
            });

            $this->closeModal();
            $this->dispatch('pengeluaran-kas.saved');
            $this->dispatch('toast', type: 'success', message: 'Pengeluaran kas berhasil diperbarui.');
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal memperbarui: ' . $e->getMessage());
        }
    }

    /* ===============================
     | KOREKSI — dipanggil dari daftar
     =============================== */
    #[On('pengeluaran-kas.openEdit')]
    public function bukaKoreksi(string $tucashkNo): void
    {
        $row = DB::table('rstxn_tucashks')->where('tucashk_no', $tucashkNo)->first();

        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data tidak ditemukan.');
            return;
        }

        if (!$this->bolehKoreksi()) {
            $this->dispatch('toast', type: 'warning', message: 'Anda tidak memiliki akses untuk mengoreksi transaksi kas.');
            return;
        }

        $this->editingNo = (string) $row->tucashk_no;
        $this->formEntry = [
            'accId' => (string) ($row->acc_id ?? ''),
            'accName' => '',
            'accIdKas' => (string) ($row->acc_id_kas ?? ''),
            'accNameKas' => '',
            'tucashkDate' => $row->tucashk_date ? Carbon::parse($row->tucashk_date)->format('d/m/Y H:i:s') : '',
            'shift' => (string) ($row->shift ?? ''),
            'tucashkDesc' => (string) ($row->tucashk_desc ?? ''),
            'tucashkNominal' => (int) ($row->tucashk_nominal ?? 0),
        ];

        $this->resetValidation();
        $this->incrementVersion('modal');

        $this->dispatch('open-modal', name: 'pengeluaran-kas-tu-actions');
        $this->dispatch('focus-input-ket-co');
    }

    /** Akun tetap dipertahankan supaya entri berikutnya cepat; keterangan & nominal dikosongkan. */
    protected function lanjutEntriBerikutnya(): void
    {
        $this->formEntry['tucashkDate'] = Carbon::now()->format('d/m/Y H:i:s');
        $this->formEntry['tucashkDesc'] = '';
        $this->formEntry['tucashkNominal'] = '';
        $this->resetValidation();
        $this->dispatch('focus-input-ket-co');
    }

    /** Kosongkan form tanpa menutup modal — kembali ke mode entri baru. */
    public function resetFormEntry(): void
    {
        $this->editingNo = null;
        $this->reset(['formEntry']);
        $this->isiTanggalDanShiftSekarang();
        $this->resetValidation();
        $this->incrementVersion('modal');
        $this->dispatch('focus-input-tanggal-co');
    }

    public function setTanggalSekarang(): void
    {
        $this->isiTanggalDanShiftSekarang();
    }

    /* ===============================
     | HAPUS — dipanggil dari daftar
     =============================== */
    #[On('pengeluaran-kas.requestDelete')]
    public function hapusDariDaftar(string $tucashkNo): void
    {
        if (!auth()->user()?->can('kasTu.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak memiliki akses untuk menghapus transaksi kas.');
            return;
        }

        try {
            $deleted = DB::table('rstxn_tucashks')->where('tucashk_no', $tucashkNo)->delete();

            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data transaksi tidak ditemukan.');
                return;
            }

            if ($this->editingNo === $tucashkNo) {
                $this->closeModal();
            }

            $this->dispatch('pengeluaran-kas.saved');
            $this->dispatch('toast', type: 'success', message: 'Transaksi berhasil dihapus.');
        } catch (QueryException $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }
};
?>

<div>
    <x-modal name="pengeluaran-kas-tu-actions" size="full" height="full" focusable>
        <div class="flex flex-col min-h-[calc(100vh-8rem)]"
            wire:key="{{ $this->renderKey('modal', [$editingNo ?? 'new']) }}"
            x-data
            x-on:focus-input-tanggal-co.window="$nextTick(() => setTimeout(() => $refs.inputTanggal?.focus(), 150))"
            x-on:focus-input-ket-co.window="$nextTick(() => setTimeout(() => { $refs.inputKet?.focus(); $refs.inputKet?.select(); }, 150))"
            x-on:focus-btn-simpan-co.window="$nextTick(() => setTimeout(() => $refs.btnSimpan?.focus(), 150))">

            {{-- HEADER --}}
            <x-modul-dokumen.header :judul="$editingNo ? 'Koreksi Pengeluaran Kas #' . $editingNo : 'Entri Pengeluaran Kas'"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                Catat pengeluaran kas (Cash-Out) di luar transaksi pelayanan RS.
                <x-slot:badge>
                    <x-badge :variant="$editingNo ? 'warning' : 'success'">
                        {{ $editingNo ? 'Mode: Koreksi' : 'Mode: Entri' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <x-border-form title="Data Pengeluaran Kas (Cash-Out)" class="max-w-3xl">
                    <div class="space-y-4">
                        {{-- 1 & 2. Tanggal + Akun Pengeluaran — sejajar --}}
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-12 items-start">
                            <div class="sm:col-span-4">
                                <x-input-label value="Tanggal" :required="true" />
                                <div class="flex items-center gap-2 mt-1">
                                    <x-text-input type="text" wire:model="formEntry.tucashkDate"
                                        placeholder="dd/mm/yyyy hh:mm:ss" class="w-full text-sm" x-ref="inputTanggal"
                                        :error="$errors->has('formEntry.tucashkDate')"
                                        x-on:keydown.enter.prevent="$refs.selectShift?.focus()" />
                                    <x-now-button wire:click.prevent="setTanggalSekarang" />
                                </div>
                                <x-input-error :messages="$errors->get('formEntry.tucashkDate')" class="mt-1" />
                            </div>

                            <div class="sm:col-span-2">
                                <x-input-label value="Shift" :required="true" />
                                <x-select-input wire:model="formEntry.shift" class="w-full mt-1" x-ref="selectShift"
                                    :error="$errors->has('formEntry.shift')"
                                    x-on:keydown.enter.prevent="($refs.lovCoWrapper?.querySelector('input:not([disabled])') || $refs.inputKet)?.focus()">
                                    <option value="">--</option>
                                    <option value="1">Shift 1</option>
                                    <option value="2">Shift 2</option>
                                    <option value="3">Shift 3</option>
                                </x-select-input>
                                <x-input-error :messages="$errors->get('formEntry.shift')" class="mt-1" />
                            </div>

                            <div class="sm:col-span-6" x-ref="lovCoWrapper">
                                <livewire:lov.akun-co.lov-akun-co target="akun-co-tu" label="Akun Pengeluaran (CO)"
                                    :initialAccId="$formEntry['accId'] ?: null" :error="$errors->has('formEntry.accId')"
                                    wire:key="lov-co-entry-{{ $editingNo ?? 'new' }}-{{ $renderVersions['modal'] ?? 0 }}" />
                                <x-input-error :messages="$errors->get('formEntry.accId')" class="mt-1" />
                            </div>
                        </div>

                        {{-- 3 & 4. Keterangan + Nominal — sejajar --}}
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-12 items-start">
                            <div class="sm:col-span-8">
                                <x-input-label value="Keterangan" :required="true" />
                                <x-text-input type="text" wire:model="formEntry.tucashkDesc"
                                    placeholder="Keterangan pengeluaran kas" class="w-full mt-1 text-sm"
                                    x-ref="inputKet" :error="$errors->has('formEntry.tucashkDesc')" x-on:keydown.enter.prevent="$refs.inputNominal?.focus()" />
                                <x-input-error :messages="$errors->get('formEntry.tucashkDesc')" class="mt-1" />
                            </div>

                            <div class="sm:col-span-4">
                                <x-input-label value="Nominal (Rp)" :required="true" />
                                <div class="mt-1">
                                    <x-text-input-number wire:model="formEntry.tucashkNominal" placeholder="0"
                                        class="text-sm" x-ref="inputNominal"
                                        :error="$errors->has('formEntry.tucashkNominal')"
                                        x-on:keydown.enter.prevent="$el.blur(); ($refs.lovKasWrapper?.querySelector('input:not([disabled])') || $refs.btnSimpan)?.focus()" />
                                </div>
                                <x-input-error :messages="$errors->get('formEntry.tucashkNominal')" class="mt-1" />
                            </div>
                        </div>

                        {{-- 5. Akun Kas --}}
                        <div x-ref="lovKasWrapper">
                            <livewire:lov.kas.lov-kas target="akun-kas-tu-co" tipe="" label="Akun Kas"
                                :initialAccId="$formEntry['accIdKas'] ?: null" :error="$errors->has('formEntry.accIdKas')"
                                wire:key="lov-kas-entry-{{ $editingNo ?? 'new' }}-{{ $renderVersions['modal'] ?? 0 }}" />
                            <x-input-error :messages="$errors->get('formEntry.accIdKas')" class="mt-1" />
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 mt-5">
                        <p class="text-xs text-muted dark:text-gray-400">
                            Urutan <span class="px-1.5 py-0.5 font-semibold rounded border border-hairline bg-canvas text-body dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">Enter</span>:
                            Tanggal → Shift → Akun Pengeluaran → Keterangan → Nominal → Akun Kas → tombol Simpan.
                            Setelah tersimpan, modal tetap terbuka dan kedua akun dipertahankan supaya entri
                            berikutnya bisa langsung diketik.
                        </p>

                        <x-secondary-button type="button" wire:click.prevent="resetFormEntry"
                            class="px-3 py-1.5 text-xs" title="Kembalikan form ke kondisi awal (kosong)">
                            <x-ikon nama="kembalikan" />
                            Kosongkan Form
                        </x-secondary-button>
                    </div>
                </x-border-form>
            </div>

            {{-- FOOTER --}}
            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        Status transaksi otomatis <strong>Posted (L)</strong> saat disimpan.
                        Shift terisi otomatis dari jam sekarang — ganti bila pengeluaran untuk shift lain.
                    </div>

                    <div class="flex justify-end gap-2">
                        <x-secondary-button type="button" wire:click="closeModal">
                            <x-ikon nama="batal" />
                            {{ $editingNo ? 'Batal' : 'Tutup' }}
                        </x-secondary-button>

                        @if ($editingNo || auth()->user()?->can('keuangan.pengeluaran-kas-tu.tambah'))
                        <x-primary-button type="button" wire:click="simpan" wire:loading.attr="disabled"
                            wire:target="simpan" x-ref="btnSimpan">
                            <span wire:loading.remove wire:target="simpan" class="inline-flex items-center gap-2">
                                <x-ikon nama="simpan" />
                                {{ $editingNo ? 'Simpan Koreksi' : 'Simpan & Posting' }}
                            </span>
                            <span wire:loading wire:target="simpan"><x-loading /> Menyimpan...</span>
                        </x-primary-button>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </x-modal>
</div>

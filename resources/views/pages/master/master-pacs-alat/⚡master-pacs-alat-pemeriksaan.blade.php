<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use App\Support\Pacs\AlatPacs;

/*
 * Detail Master Alat PACS: pemeriksaan yang dilayani satu alat (RSMST_PACS_ALAT_PEMERIKSAANS, docs/ddl-pacs-alat-pemeriksaan.sql).
 * Di EMR dokter memilih nama alat, lalu salah satu pemeriksaan ini. LOINC di-mapping seperti Master Radiologi (LOV + cek ke daftar
 * resmi SATUSEHAT) dan dibaca saat kirim, jadi boleh diisi belakangan.
 */
new class extends Component {
    #[Locked]
    public ?int $alatId = null;
    #[Locked]
    public string $alatName = '';

    /** null = menambah pemeriksaan baru */
    #[Locked]
    public ?int $pemeriksaanId = null;
    public string $pemeriksaanName = '';
    public string $templateBacaan = '';
    #[Locked]
    public string $loincCode = '';
    #[Locked]
    public string $loincDisplay = '';
    public string $activeStatus = '1';

    /** LOV LOINC dipasang ulang tiap ganti baris. */
    public int $versiForm = 0;

    #[On('master.pacs-alat.openPemeriksaan')]
    #[Authorize('master.pacs-alat.ubah')]
    public function openPemeriksaan(int $alatId): void
    {
        $alat = DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->first();
        if (!$alat || !AlatPacs::terimaPemeriksaanAlat($alat)) {
            $this->dispatch('toast', type: 'warning', message: 'Alat tidak ditemukan atau tidak menerima Pemeriksaan Alat.');
            return;
        }
        if (!AlatPacs::pemeriksaanSiap()) {
            $this->dispatch('toast', type: 'error', message: 'Tabel pemeriksaan alat belum dipasang (docs/ddl-pacs-alat-pemeriksaan.sql).');
            return;
        }
        $this->alatId = (int) $alat->alat_id;
        $this->alatName = (string) $alat->alat_name;
        $this->kosongkanForm();
        $this->dispatch('open-modal', name: 'master-pacs-alat-pemeriksaan');
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'master-pacs-alat-pemeriksaan');
        $this->reset(['alatId', 'alatName']);
        $this->kosongkanForm();
    }

    public function kosongkanForm(): void
    {
        $this->reset(['pemeriksaanId', 'pemeriksaanName', 'templateBacaan', 'loincCode', 'loincDisplay', 'activeStatus']);
        $this->segarkanForm();
    }

    private function segarkanForm(): void
    {
        $this->resetValidation();
        $this->versiForm++;
        $this->dispatch('master-pacs-alat-pemeriksaan.reload');
    }

    #[Computed]
    public function rows()
    {
        return $this->alatId
            ? DB::table('rsmst_pacs_alat_pemeriksaans')->where('alat_id', $this->alatId)->orderBy('pemeriksaan_name')
                ->get(['pemeriksaan_id', 'pemeriksaan_name', 'loinc_code', 'loinc_display', 'active_status'])
            : collect();
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function editPemeriksaan(int $pemeriksaanId): void
    {
        $row = DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', $pemeriksaanId)->where('alat_id', $this->alatId)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Pemeriksaan tidak ditemukan.');
            return;
        }
        $this->pemeriksaanId = (int) $row->pemeriksaan_id;
        $this->pemeriksaanName = (string) $row->pemeriksaan_name;
        $this->templateBacaan = (string) $row->template_bacaan;
        $this->loincCode = (string) $row->loinc_code;
        $this->loincDisplay = (string) $row->loinc_display;
        $this->activeStatus = (string) $row->active_status;
        $this->segarkanForm();
    }

    /* ======================= LOINC (pola Master Radiologi) ======================= */

    #[On('lov.selected.loincPacsAlat')]
    public function onLoincPacsAlatSelected(string $target, ?array $payload): void
    {
        $this->loincCode = (string) ($payload['loinc_code'] ?? '');
        $this->loincDisplay = mb_substr((string) ($payload['display'] ?? ''), 0, 200);
    }

    #[On('lov.cleared.loincPacsAlat')]
    public function onLoincPacsAlatCleared(string $target): void
    {
        $this->reset(['loincCode', 'loincDisplay']);
    }

    /** Cek ke daftar resmi SATUSEHAT (rsmst_loinc_codes); LOV juga mencari ke tx.fhir.org yang katalognya lebih luas. */
    public function cekLoincKeSatuSehat(): void
    {
        $row = DB::table('rsmst_loinc_codes')->where('loinc_code', $this->loincCode)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: "Kode {$this->loincCode} tidak ada di daftar resmi SATUSEHAT — kemungkinan besar ditolak saat kirim.");
            return;
        }
        $nama = trim((string) $row->display_id) ?: trim((string) $row->display);
        $this->dispatch('toast', type: 'success', message: "Kode {$this->loincCode} terdaftar di SATUSEHAT: {$nama}");
    }

    /* ======================= SIMPAN & HAPUS ======================= */

    protected function rules(): array
    {
        return [
            'pemeriksaanName' => ['required', 'string', 'max:100'],
            'templateBacaan' => ['nullable', 'string', 'max:4000'],
            'activeStatus' => ['required', 'in:0,1'],
        ];
    }

    protected function messages(): array
    {
        return ['required' => ':attribute wajib diisi.', 'max' => ':attribute maksimal :max karakter.', 'in' => ':attribute tidak valid.'];
    }

    protected function validationAttributes(): array
    {
        return ['pemeriksaanName' => 'Nama Pemeriksaan', 'templateBacaan' => 'Template Bacaan', 'activeStatus' => 'Status'];
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function savePemeriksaan(): void
    {
        if (!$this->alatId) {
            return;
        }
        $this->pemeriksaanName = trim($this->pemeriksaanName);
        $data = $this->validate();
        $sudahAda = DB::table('rsmst_pacs_alat_pemeriksaans')->where('alat_id', $this->alatId)
            ->whereRaw('UPPER(pemeriksaan_name) = ?', [mb_strtoupper($data['pemeriksaanName'])])
            ->when($this->pemeriksaanId, fn($query) => $query->where('pemeriksaan_id', '<>', $this->pemeriksaanId))->exists();
        if ($sudahAda) {
            $this->addError('pemeriksaanName', 'Nama Pemeriksaan sudah ada di alat ini.');
            return;
        }

        $payload = [
            'pemeriksaan_name' => $data['pemeriksaanName'],
            'template_bacaan' => $data['templateBacaan'] ?: null,
            'loinc_code' => $this->loincCode ?: null,
            'loinc_display' => $this->loincCode !== '' ? $this->loincDisplay : null,
            'active_status' => $data['activeStatus'],
        ];
        try {
            if ($this->pemeriksaanId) {
                DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', $this->pemeriksaanId)->where('alat_id', $this->alatId)->update($payload);
            } else {
                DB::table('rsmst_pacs_alat_pemeriksaans')->insert([
                    'pemeriksaan_id' => (int) DB::table('rsmst_pacs_alat_pemeriksaans')->max('pemeriksaan_id') + 1, 'alat_id' => $this->alatId, ...$payload]);
            }
        } catch (QueryException $exception) {
            report($exception);
            $this->dispatch('toast', type: 'error', message: 'Pemeriksaan gagal disimpan. Coba simpan lagi.');
            return;
        }
        $this->selesai("Pemeriksaan {$data['pemeriksaanName']} disimpan.");
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function deletePemeriksaan(int $pemeriksaanId): void
    {
        DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', $pemeriksaanId)->where('alat_id', $this->alatId)->delete();
        $this->selesai('Pemeriksaan dihapus. Nomor A... yang sudah dibuat tetap ada.');
    }

    private function selesai(string $pesan): void
    {
        unset($this->rows);
        $this->kosongkanForm();
        $this->dispatch('master.pacs-alat.saved');
        $this->dispatch('toast', type: 'success', message: $pesan);
    }
};
?>

<div>
    <x-modal name="master-pacs-alat-pemeriksaan" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full">
            <x-modul-dokumen.header :judul="'Pemeriksaan · ' . $alatName" tutup="closeModal"
                ikon="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                Dokter memilih alat ini di EMR, lalu salah satu pemeriksaan di bawah.
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-4xl space-y-4">
                    <x-modul-dokumen.tabel-daftar :kolom="['Pemeriksaan', 'LOINC', 'Status', 'Aksi' => 'text-center']">
                        @forelse ($this->rows as $row)
                            <tbody class="border-b border-hairline dark:border-gray-700" wire:key="pemeriksaan-alat-{{ $row->pemeriksaan_id }}">
                                <tr>
                                    <td class="px-4 py-3 text-base font-semibold text-ink dark:text-gray-100">{{ $row->pemeriksaan_name }}</td>
                                    <td class="px-4 py-3">
                                        @if (filled($row->loinc_code))
                                            <div class="font-mono">{{ $row->loinc_code }}</div>
                                            <div class="text-sm text-muted">{{ $row->loinc_display }}</div>
                                        @else
                                            <x-badge variant="gray">Belum di-mapping</x-badge>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <x-badge :variant="(string) $row->active_status === '1' ? 'success' : 'gray'">{{ (string) $row->active_status === '1' ? 'Aktif' : 'Tidak Aktif' }}</x-badge>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex justify-center gap-2">
                                            <x-action-edit wire:click="editPemeriksaan({{ $row->pemeriksaan_id }})" />
                                            <x-action-delete :action="'deletePemeriksaan(' . $row->pemeriksaan_id . ')'" title="Hapus Pemeriksaan"
                                                :message="'Yakin hapus pemeriksaan ' . $row->pemeriksaan_name . ' dari alat ini?'" />
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <x-modul-dokumen.baris-kosong :kolom="4" pesan="Belum ada pemeriksaan di alat ini" />
                        @endforelse
                    </x-modul-dokumen.tabel-daftar>

                    <x-border-form :title="$pemeriksaanId ? 'Ubah Pemeriksaan' : 'Tambah Pemeriksaan'">
                        <div class="space-y-5">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label value="Nama Pemeriksaan" required />
                                    <x-text-input wire:model="pemeriksaanName" :error="$errors->has('pemeriksaanName')" class="w-full mt-1" maxlength="100"
                                        placeholder="Contoh: EKG" />
                                    <x-input-error :messages="$errors->get('pemeriksaanName')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Dipilih dokter dan tercetak di hasil.</p>
                                </div>
                                <div>
                                    <x-input-label value="Status" />
                                    <div class="mt-3">
                                        <x-toggle wire:model.live="activeStatus" trueValue="1" falseValue="0">
                                            {{ $activeStatus === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                        </x-toggle>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <livewire:lov.loinc.lov-loinc target="loincPacsAlat" label="Kode LOINC (Satu Sehat)"
                                    placeholder="Ketik nama pemeriksaan / kode LOINC..." :initialLoincCode="$loincCode ?: null"
                                    :disabled="false" wire:key="lov-loinc-pacs-alat-{{ $versiForm }}" />
                                <div class="flex flex-wrap items-center gap-2 mt-2">
                                    <x-outline-button type="button" wire:click="cekLoincKeSatuSehat" :disabled="$loincCode === ''"
                                        wire:loading.attr="disabled" wire:target="cekLoincKeSatuSehat">
                                        <x-ikon nama="cari" /> Cek ke Satu Sehat
                                    </x-outline-button>
                                    @if ($loincCode !== '')
                                        <span class="text-sm text-muted">{{ $loincCode }} · {{ $loincDisplay }}</span>
                                    @endif
                                </div>
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">Boleh diisi belakangan. Selama kosong, hasilnya tersimpan di PACS dan belum dikirim ke SATUSEHAT.</p>
                            </div>

                            <div>
                                <x-input-label value="Template Bacaan" />
                                <x-tinymce-editor name="templateBacaan" placeholder="Isi awal Hasil Bacaan, boleh kosong" height="380"
                                    modal-event="master-pacs-alat-pemeriksaan" flush-event="master-pacs-alat-pemeriksaan.flush"
                                    reload-event="master-pacs-alat-pemeriksaan.reload"
                                    content-style="body{font-size:16px} table{width:100%;border-collapse:collapse} td,th{border:1px solid #9ca3af;padding:6px 10px} td:first-child{font-weight:600}"
                                    class="mt-1" />
                                <x-input-error :messages="$errors->get('templateBacaan')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">Muncul saat dokter membuka bacaan yang masih kosong.</p>
                            </div>
                        </div>
                    </x-border-form>
                </div>
            </div>

            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-2">
                    <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    @if ($pemeriksaanId)
                        <x-secondary-button type="button" wire:click="kosongkanForm"><x-ikon nama="batal" /> Batal Ubah</x-secondary-button>
                    @endif
                    <x-primary-button type="button" wire:loading.attr="disabled" wire:target="savePemeriksaan"
                        x-on:click="window.dispatchEvent(new Event('master-pacs-alat-pemeriksaan.flush')); $nextTick(() => $wire.savePemeriksaan())">
                        <x-ikon nama="simpan" /> {{ $pemeriksaanId ? 'Simpan Perubahan' : 'Simpan Pemeriksaan' }}
                    </x-primary-button>
                </div>
            </div>
        </div>
    </x-modal>
</div>

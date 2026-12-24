<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Database\QueryException;
use App\Support\Pacs\AlatPacs;
use App\Support\Pacs\WorklistAlat;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait;

    #[Locked]
    public string $formMode = 'create'; // create|edit
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    #[Locked]
    public ?int $alatId = null;
    public string $alatName = '';
    public string $aeTitle = '';
    public string $ipAlat = '';
    public string $portAlat = '104';
    public string $modalitas = 'DX';
    public string $lokasi = 'RAD';
    public string $poliId = '';
    public string $activeStatus = '1';

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    #[On('master.pacs-alat.openCreate')]
    #[Authorize('master.pacs-alat.tambah')]
    public function openCreate(): void
    {
        $this->resetFormFields();
        $this->formMode = 'create';
        $this->resetValidation();
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-pacs-alat-actions');
    }

    #[On('master.pacs-alat.openEdit')]
    #[Authorize('master.pacs-alat.ubah')]
    public function openEdit(int $alatId): void
    {
        $row = DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data alat tidak ditemukan.');
            return;
        }
        $this->resetFormFields();
        $this->formMode = 'edit';
        $this->alatId = (int) $row->alat_id;
        $this->alatName = (string) $row->alat_name;
        $this->aeTitle = (string) $row->ae_title;
        $this->ipAlat = (string) $row->ip_alat;
        $this->portAlat = (string) $row->port_alat;
        $this->modalitas = (string) $row->modalitas;
        // Nilai lama POLI (versi pertama) = Pemeriksaan Alat.
        $this->lokasi = AlatPacs::terimaPemeriksaanAlat($row) ? 'ALAT' : 'RAD';
        $this->poliId = (string) ($row->poli_id ?? '');
        $this->activeStatus = (string) $row->active_status;
        $this->resetValidation();
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-pacs-alat-actions');
    }

    public function closeModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'master-pacs-alat-actions');
    }

    protected function resetFormFields(): void
    {
        $this->reset(['alatId', 'alatName', 'aeTitle', 'ipAlat', 'portAlat', 'modalitas', 'lokasi', 'poliId', 'activeStatus']);
        $this->resetVersion();
    }

    /** Pilihan poli untuk lokasi Poli. */
    public function poliList(): array
    {
        return DB::table('rsmst_polis')->orderBy('poli_desc')->pluck('poli_desc', 'poli_id')->all();
    }

    protected function rules(): array
    {
        $aeTitleUnik = Rule::unique('rsmst_pacs_alats', 'ae_title');

        return [
            'alatName' => ['required', 'string', 'max:100'],
            // AE Title DICOM: maksimal 16 karakter, tanpa garis miring terbalik / karakter kendali.
            'aeTitle' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9_.\- ]+$/', $this->formMode === 'edit' ? $aeTitleUnik->ignore($this->alatId, 'alat_id') : $aeTitleUnik],
            'ipAlat' => ['required', 'ip'],
            'portAlat' => ['required', 'integer', 'between:1,65535'],
            'modalitas' => ['required', Rule::in(array_keys(AlatPacs::MODALITAS))],
            'lokasi' => ['required', Rule::in(array_keys(AlatPacs::LOKASI))],
            // Hanya untuk Pemeriksaan Alat; kosong = pasien RJ semua poli.
            'poliId' => ['nullable', Rule::exists('rsmst_polis', 'poli_id')],
            'activeStatus' => ['required', Rule::in(['0', '1'])],
        ];
    }

    protected function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max karakter.',
            'aeTitle.regex' => ':attribute hanya huruf, angka, spasi, titik, garis bawah, dan tanda minus.',
            'aeTitle.unique' => ':attribute sudah dipakai alat lain.',
            'ipAlat.ip' => ':attribute tidak valid, contoh 172.8.8.51.',
            'portAlat.integer' => ':attribute harus angka.',
            'portAlat.between' => ':attribute antara 1 dan 65535.',
            'poliId.exists' => ':attribute tidak ditemukan.',
            'in' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'alatName' => 'Nama Alat',
            'aeTitle' => 'AE Title',
            'ipAlat' => 'IP Alat',
            'portAlat' => 'Port',
            'modalitas' => 'Modalitas',
            'lokasi' => 'Menerima Order',
            'poliId' => 'Poli RJ',
            'activeStatus' => 'Status Aktif',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.pacs-alat.tambah' : 'master.pacs-alat.ubah');
        $this->aeTitle = trim($this->aeTitle);
        $this->ipAlat = trim($this->ipAlat);
        $data = $this->validate();

        $payload = [
            'alat_name' => trim($data['alatName']),
            'ae_title' => $data['aeTitle'],
            'ip_alat' => $data['ipAlat'],
            'port_alat' => (int) $data['portAlat'],
            'modalitas' => $data['modalitas'],
            'lokasi' => $data['lokasi'],
            'poli_id' => $data['lokasi'] === 'ALAT' && filled($data['poliId']) ? $data['poliId'] : null,
            'active_status' => $data['activeStatus'],
        ];

        // Alamat alat yang sudah terdaftar berubah → dicabut dulu, petugas mendaftarkan ulang sesudah dicek.
        $lama = $this->formMode === 'edit' ? DB::table('rsmst_pacs_alats')->where('alat_id', $this->alatId)->first() : null;
        $perluCabut = $lama && (string) $lama->terdaftar_orthanc === '1' && ($data['activeStatus'] !== '1'
            || trim((string) $lama->ae_title) !== $data['aeTitle'] || trim((string) $lama->ip_alat) !== $data['ipAlat'] || (int) $lama->port_alat !== (int) $data['portAlat']);

        try {
            if ($this->formMode === 'create') {
                DB::table('rsmst_pacs_alats')->insert(['alat_id' => (int) DB::table('rsmst_pacs_alats')->max('alat_id') + 1, 'terdaftar_orthanc' => '0', ...$payload]);
            } else {
                DB::table('rsmst_pacs_alats')->where('alat_id', $this->alatId)->update($payload);
            }
        } catch (QueryException $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Alat gagal disimpan: ' . (str_contains($e->getMessage(), 'ORA-00001') ? 'AE Title atau nomor alat sudah dipakai, coba simpan lagi.' : 'kesalahan database.'));
            return;
        }

        $this->closeModal();
        if ($perluCabut) {
            $this->cabutDanLapor($this->alatId, 'Alat disimpan dan dicabut dari Orthanc karena alamat/statusnya berubah. Tekan Daftarkan setelah dicek.');
            return;
        }
        $this->selesai(match (true) {
            $this->formMode === 'create' => 'Alat disimpan, belum terdaftar di Orthanc. Tekan Daftarkan untuk memasangnya.',
            $lama && (string) $lama->terdaftar_orthanc === '1' => 'Alat disimpan, tetap terdaftar di Orthanc.',
            default => 'Alat disimpan, belum terdaftar di Orthanc.',
        });
    }

    #[On('master.pacs-alat.toggleActive')]
    #[Authorize('master.pacs-alat.ubah')]
    public function toggleActive(int $alatId): void
    {
        $statusSekarang = (string) DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->value('active_status');
        $statusBaru = $statusSekarang === '1' ? '0' : '1';
        DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->update(['active_status' => $statusBaru]);
        $statusBaru === '1'
            ? $this->selesai('Alat diaktifkan. Tekan Daftarkan untuk memasangnya di Orthanc.')
            : $this->cabutDanLapor($alatId, 'Alat dinonaktifkan dan dicabut dari Orthanc.');
    }

    #[On('master.pacs-alat.requestDelete')]
    #[Authorize('master.pacs-alat.hapus')]
    public function deleteFromGrid(int $alatId): void
    {
        if (!DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->exists()) {
            $this->dispatch('toast', type: 'error', message: 'Data alat tidak ditemukan.');
            return;
        }
        $tercabut = app(WorklistAlat::class)->cabutAlat($alatId);
        DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->delete();
        $this->selesai($tercabut ? 'Alat dihapus dan dicabut dari Orthanc.' : 'Alat dihapus. Orthanc tidak bisa dihubungi; sisa pendaftarannya dicabut saat Pasang Ulang di Orthanc.', $tercabut ? 'success' : 'warning');
    }

    private function cabutDanLapor(int $alatId, string $pesan): void
    {
        $tercabut = app(WorklistAlat::class)->cabutAlat($alatId);
        $this->selesai($tercabut ? $pesan : 'Tersimpan, tetapi Orthanc tidak bisa dihubungi; alat dicabut saat Pasang Ulang di Orthanc.', $tercabut ? 'success' : 'warning');
    }

    /** Daftar di halaman disegarkan; worklist yang menyala ikut disamakan supaya order alat yang berubah langsung benar. */
    private function selesai(string $pesan, string $jenis = 'success'): void
    {
        $this->dispatch('master.pacs-alat.saved');
        if (WorklistAlat::aktif()) {
            try {
                app(WorklistAlat::class)->sinkron();
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->dispatch('toast', type: $jenis, message: $pesan);
    }
};
?>

<div>
    <x-modal name="master-pacs-alat-actions" size="full" height="full" focusable>
        <x-dirty-modal-content name="master-pacs-alat-actions" event="master.pacs-alat.saved" label="Alat PACS"
            wrapperClass="flex flex-col min-h-full"
            :wireKey="$this->renderKey('modal', [$formMode, $formMode === 'edit' ? $alatId : 'new'])">

            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Alat PACS' : 'Tambah Alat PACS'"
                ikon="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"
                tutupAlpine="tryClose()">
                Data dari vendor alat. Simpan belum mendaftarkan alat di Orthanc; tekan Daftarkan di daftar alat sesudah dicek.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div class="max-w-4xl space-y-4">
                    <x-border-form title="Identitas Alat">
                        <div class="space-y-5">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label value="Nama Alat" />
                                    <x-text-input wire:model="alatName" :error="$errors->has('alatName')" class="w-full mt-1"
                                        placeholder="Contoh: USG Poli Kandungan 1" />
                                    <x-input-error :messages="$errors->get('alatName')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Status" />
                                    <div class="mt-3">
                                        <x-toggle wire:model.live="activeStatus" trueValue="1" falseValue="0">
                                            {{ $activeStatus === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                        </x-toggle>
                                    </div>
                                    <x-input-error :messages="$errors->get('activeStatus')" class="mt-1" />
                                </div>
                            </div>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <x-input-label value="AE Title" />
                                    <x-text-input wire:model="aeTitle" :error="$errors->has('aeTitle')" class="w-full mt-1" maxlength="16"
                                        placeholder="Contoh: USG_KDG1" />
                                    <x-input-error :messages="$errors->get('aeTitle')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Persis seperti di alat, huruf besar/kecil berpengaruh.</p>
                                </div>
                                <div>
                                    <x-input-label value="IP Alat" />
                                    <x-text-input wire:model="ipAlat" :error="$errors->has('ipAlat')" class="w-full mt-1" placeholder="172.8.8.51" />
                                    <x-input-error :messages="$errors->get('ipAlat')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Port" />
                                    <x-text-input wire:model="portAlat" :error="$errors->has('portAlat')" class="w-full mt-1" inputmode="numeric" />
                                    <x-input-error :messages="$errors->get('portAlat')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Port DICOM alat, biasanya 104.</p>
                                </div>
                            </div>
                        </div>
                    </x-border-form>

                    <x-border-form title="Order yang Ditampilkan di Alat">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label value="Modalitas" />
                                <x-select-input wire:model="modalitas" :error="$errors->has('modalitas')" class="w-full mt-1">
                                    @foreach (AlatPacs::MODALITAS as $kode => $nama)
                                        <option value="{{ $kode }}">{{ $nama }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('modalitas')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">DX dan CR sama-sama menerima order foto rontgen.</p>
                            </div>
                            <div>
                                <x-input-label value="Menerima Order" />
                                <x-select-input wire:model.live="lokasi" :error="$errors->has('lokasi')" class="w-full mt-1">
                                    @foreach (AlatPacs::LOKASI as $kode => $nama)
                                        <option value="{{ $kode }}">{{ $nama }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('lokasi')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                    {{ $lokasi === 'ALAT' ? 'Nomor A... yang dibuat dokter di EMR RJ, UGD, dan RI.' : 'Order radiologi dari RJ, UGD, dan RI.' }}
                                </p>
                            </div>
                            @if ($lokasi === 'ALAT')
                                <div>
                                    <x-input-label value="Poli RJ" />
                                    <x-select-input wire:model="poliId" :error="$errors->has('poliId')" class="w-full mt-1">
                                        <option value="">Semua poli</option>
                                        @foreach ($this->poliList() as $idPoli => $namaPoli)
                                            <option value="{{ $idPoli }}">{{ $namaPoli }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('poliId')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Menyaring pasien RJ saja. Pasien UGD dan RI selalu ikut.</p>
                                </div>
                            @endif
                        </div>
                    </x-border-form>
                </div>
            </div>

            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">Di alat, arahkan worklist dan kirim gambar ke AE SIPACS, IP server Orthanc, port 4242.</div>
                    <div class="flex justify-end gap-2">
                        <x-secondary-button type="button" x-on:click="tryClose()">
                            <x-ikon nama="batal" />
                            Batal
                        </x-secondary-button>
                        <x-primary-button type="button" wire:click="save" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </x-primary-button>
                    </div>
                </div>
            </div>
        </x-dirty-modal-content>
    </x-modal>
</div>

<?php

use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use App\Support\MediaDisplay;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use WithRenderVersioningTrait, WithFileUploads;

    #[Locked]
    public string $formMode = 'create';
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public int $originalId = 0;
    #[Locked]
    public string $jenisTersimpan = '';
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    public array $form = [];
    public $fileMedia = null;

    public function mount(): void
    {
        $this->registerAreas(['modal']);
        $this->resetForm();
    }

    #[On('master.media-display.openCreate')]
    #[Authorize('master.media-display.tambah')]
    public function openCreate(): void
    {
        $this->resetForm();
        $this->formMode = 'create';
        $this->originalId = 0;
        $this->jenisTersimpan = '';
        $this->form['urutan'] = (string) (((int) DB::table(MediaDisplay::TABEL)->max('urutan')) + 10);
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-media-display-actions');
    }

    #[On('master.media-display.openEdit')]
    #[Authorize('master.media-display.ubah')]
    public function openEdit(int $mediaNo): void
    {
        $row = DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Media tidak ditemukan.');
            return;
        }

        $this->resetForm();
        $this->formMode = 'edit';
        $this->originalId = $mediaNo;
        $this->jenisTersimpan = (string) $row->jenis;
        $this->form = [
            'judul' => (string) $row->judul,
            'urutan' => (string) ($row->urutan ?? 0),
            'durasiDetik' => (string) ($row->durasi_detik ?: MediaDisplay::DURASI_FOTO_BAWAAN),
            'tglMulai' => $row->tgl_mulai ? Carbon::parse($row->tgl_mulai)->format('Y-m-d') : '',
            'tglSelesai' => $row->tgl_selesai ? Carbon::parse($row->tgl_selesai)->format('Y-m-d') : '',
            'activeStatus' => (string) $row->active_status === '1',
        ];

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-media-display-actions');
    }

    #[On('master.media-display.requestDelete')]
    #[Authorize('master.media-display.hapus')]
    public function hapusMedia(int $mediaNo): void
    {
        $row = DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->select('nama_berkas')->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Media tidak ditemukan.');
            return;
        }

        DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->delete();
        $this->hapusBerkas((string) $row->nama_berkas);

        $this->dispatch('toast', type: 'success', message: 'Media berhasil dihapus.');
        $this->dispatch('master.media-display.saved');
    }

    protected function rules(): array
    {
        $ekstensiDiizinkan = implode(',', [...MediaDisplay::EKSTENSI_VIDEO, ...MediaDisplay::EKSTENSI_FOTO]);

        return [
            'form.judul' => 'required|string|max:200',
            'form.urutan' => 'required|integer|min:0|max:99999',
            'form.durasiDetik' => 'required|integer|min:1|max:600',
            'form.tglMulai' => 'nullable|date',
            'form.tglSelesai' => 'nullable|date|after_or_equal:form.tglMulai',
            'form.activeStatus' => 'boolean',
            'fileMedia' => [
                $this->formMode === 'create' ? 'required' : 'nullable',
                'file',
                'mimes:' . $ekstensiDiizinkan,
                'max:' . MediaDisplay::MAKS_VIDEO_KB,
                function (string $atribut, $berkas, \Closure $gagal) {
                    $jenis = MediaDisplay::jenisDariEkstensi($berkas->getClientOriginalExtension());
                    if ($jenis === MediaDisplay::JENIS_FOTO && $berkas->getSize() > MediaDisplay::MAKS_FOTO_KB * 1024) {
                        $gagal('Foto maksimal ' . (MediaDisplay::MAKS_FOTO_KB / 1024) . ' MB.');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'form.judul.required' => ':attribute wajib diisi.',
            'form.judul.max' => ':attribute maksimal :max karakter.',
            'form.urutan.required' => ':attribute wajib diisi.',
            'form.urutan.integer' => ':attribute harus angka.',
            'form.durasiDetik.required' => ':attribute wajib diisi.',
            'form.durasiDetik.min' => ':attribute minimal 1 detik.',
            'form.durasiDetik.max' => ':attribute maksimal 600 detik.',
            'form.durasiDetik.integer' => ':attribute harus angka bulat.',
            'form.tglSelesai.after_or_equal' => ':attribute tidak boleh sebelum tanggal mulai.',
            'form.tglSelesai.date' => ':attribute bukan tanggal yang valid.',
            'fileMedia.required' => 'Pilih berkas video atau foto.',
            'fileMedia.mimes' => 'Format harus MP4/WEBM (video) atau JPG/PNG/WEBP (foto).',
            'fileMedia.max' => 'Video maksimal ' . (MediaDisplay::MAKS_VIDEO_KB / 1024) . ' MB.',
            'fileMedia.uploaded' => 'Berkas gagal diunggah — kemungkinan melebihi batas unggah server.',
            'fileMedia.file' => ':attribute harus berupa berkas.',
            'form.urutan.max' => ':attribute maksimal :max.',
            'form.urutan.min' => ':attribute minimal :min.',
            'form.tglMulai.date' => ':attribute bukan tanggal yang valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'form.judul' => 'Judul',
            'form.urutan' => 'Urutan',
            'form.durasiDetik' => 'Durasi',
            'form.tglMulai' => 'Tanggal mulai',
            'form.tglSelesai' => 'Tanggal selesai',
            'fileMedia' => 'Berkas',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.media-display.tambah' : 'master.media-display.ubah');

        $this->validate();

        $sekarang = Carbon::now(config('app.timezone'));
        $namaUser = auth()->user()?->myuser_name;

        $payload = [
            'judul' => trim($this->form['judul']),
            'urutan' => (int) $this->form['urutan'],
            'durasi_detik' => (int) $this->form['durasiDetik'],
            'tgl_mulai' => $this->form['tglMulai'] !== '' ? Carbon::parse($this->form['tglMulai'])->startOfDay() : null,
            'tgl_selesai' => $this->form['tglSelesai'] !== '' ? Carbon::parse($this->form['tglSelesai'])->startOfDay() : null,
            'active_status' => $this->form['activeStatus'] ? '1' : '0',
            'updated_date' => $sekarang,
            'updated_by' => $namaUser,
        ];

        $mediaNo = $this->formMode === 'create'
            ? (int) DB::selectOne('SELECT SEQ_MEDIA_DISPLAYS.NEXTVAL AS nomor FROM DUAL')->nomor
            : $this->originalId;

        $berkasBaru = null;
        if ($this->fileMedia) {
            try {
                $berkasBaru = $this->simpanBerkas($mediaNo);
            } catch (\RuntimeException $galat) {
                $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $galat->getMessage());
                return;
            }
            $payload = [...$payload, ...$berkasBaru];
        }

        try {
            if ($this->formMode === 'create') {
                DB::table(MediaDisplay::TABEL)->insert([
                    'media_no' => $mediaNo,
                    'created_date' => $sekarang,
                    'created_by' => $namaUser,
                    ...$payload,
                ]);
            } else {
                $namaBerkasLama = (string) DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->value('nama_berkas');
                DB::table(MediaDisplay::TABEL)->where('media_no', $mediaNo)->update($payload);
                if ($berkasBaru !== null && $namaBerkasLama !== '' && $namaBerkasLama !== $berkasBaru['nama_berkas']) {
                    $this->hapusBerkas($namaBerkasLama);
                }
            }
        } catch (\Throwable $galat) {
            // Baris gagal tersimpan → jangan tinggalkan berkas yatim di server.
            if ($berkasBaru !== null) {
                $this->hapusBerkas($berkasBaru['nama_berkas']);
            }
            throw $galat;
        }

        $this->dispatch('toast', type: 'success', message: 'Media berhasil disimpan.');
        $this->closeModal();
        $this->dispatch('master.media-display.saved');
    }

    /** Simpan berkas unggahan; kembalikan kolom berkas untuk tabel. */
    private function simpanBerkas(int $mediaNo): array
    {
        $ekstensi = strtolower($this->fileMedia->getClientOriginalExtension());
        $jenis = MediaDisplay::jenisDariEkstensi($ekstensi);
        if ($jenis === null) {
            throw new \RuntimeException('format berkas tidak dikenali.');
        }

        $namaBerkas = 'media-' . $mediaNo . '-' . now()->format('YmdHis') . '.' . $ekstensi;
        $this->fileMedia->storeAs(MediaDisplay::FOLDER_UPLOAD, $namaBerkas, 'local');
        // Disk 'local' ber-'throw' => false dan storeAs() Livewire tak memeriksa hasil put(): gagal tulis
        // (mis. folder tak boleh dibuat user web server) harus dicek sendiri sebelum dicatat ke DB.
        if (!Storage::disk('local')->exists(MediaDisplay::FOLDER_UPLOAD . '/' . $namaBerkas)) {
            throw new \RuntimeException('berkas gagal disimpan ke server. Periksa izin tulis folder storage/app/private/' . MediaDisplay::FOLDER_UPLOAD . '.');
        }

        return [
            'jenis' => $jenis,
            'nama_berkas' => $namaBerkas,
            'nama_asli' => mb_substr($this->fileMedia->getClientOriginalName(), 0, 200),
            'mime_type' => mb_substr((string) $this->fileMedia->getMimeType(), 0, 100),
            'ukuran_byte' => (int) $this->fileMedia->getSize(),
        ];
    }

    private function hapusBerkas(string $namaBerkas): void
    {
        if (MediaDisplay::namaBerkasValid($namaBerkas)) {
            Storage::disk('local')->delete(MediaDisplay::FOLDER_UPLOAD . '/' . $namaBerkas);
        }
    }

    public function closeModal(): void
    {
        $this->resetForm();
        $this->dispatch('close-modal', name: 'master-media-display-actions');
        $this->resetVersion();
    }

    private function resetForm(): void
    {
        $this->form = [
            'judul' => '',
            'urutan' => '0',
            'durasiDetik' => (string) MediaDisplay::DURASI_FOTO_BAWAAN,
            'tglMulai' => '',
            'tglSelesai' => '',
            'activeStatus' => true,
        ];
        $this->fileMedia = null;
        $this->resetValidation();
    }
};
?>

<div>
    <x-modal name="master-media-display-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-media-display-actions"
            event="master.media-display.saved"
            label="Media"
            :wireKey="$this->renderKey('modal', [$formMode, $originalId])">

            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Media Display' : 'Unggah Media Display'"
                ikon="M15.75 10.5l4.72-4.72a.75.75 0 011.28.53v11.38a.75.75 0 01-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 002.25-2.25v-9a2.25 2.25 0 00-2.25-2.25h-9A2.25 2.25 0 002.25 7.5v9a2.25 2.25 0 002.25 2.25z"
                tutupAlpine="tryClose()">
                Video atau foto yang diputar berulang di layar TV publik.
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20">
                <x-border-form title="Data Media">
                    {{-- Baris 1: Judul selebar form · Baris 2: Urutan, Durasi, Tayang mulai, Tayang sampai --}}
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-input-label value="Judul" :required="true" />
                            <x-text-input wire:model="form.judul" maxlength="200"
                                placeholder="mis. Video Profil RS, Info Jadwal Libur"
                                :error="$errors->has('form.judul')" class="w-full mt-1" />
                            <x-input-error :messages="$errors->get('form.judul')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Urutan" :required="true" />
                            <x-text-input wire:model="form.urutan" type="number" min="0"
                                :error="$errors->has('form.urutan')" class="w-full mt-1" />
                            <x-input-error :messages="$errors->get('form.urutan')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Durasi foto (detik)" :required="true" />
                            <x-text-input wire:model="form.durasiDetik" type="number" min="1" max="600"
                                :error="$errors->has('form.durasiDetik')" class="w-full mt-1" />
                            <x-input-error :messages="$errors->get('form.durasiDetik')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Tayang mulai (opsional)" />
                            <x-text-input wire:model="form.tglMulai" type="date"
                                :error="$errors->has('form.tglMulai')" class="w-full mt-1" />
                            <x-input-error :messages="$errors->get('form.tglMulai')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Tayang sampai (opsional)" />
                            <x-text-input wire:model="form.tglSelesai" type="date"
                                :error="$errors->has('form.tglSelesai')" class="w-full mt-1" />
                            <x-input-error :messages="$errors->get('form.tglSelesai')" class="mt-1" />
                        </div>
                        <div class="sm:col-span-2 lg:col-span-4">
                            <x-toggle wire:model="form.activeStatus" :trueValue="true" :falseValue="false" label="Tayangkan di layar" />
                        </div>

                        {{-- Progres unggah dari event livewire-upload-* (video besar bisa makan waktu) --}}
                        <div class="sm:col-span-2 lg:col-span-4"
                            x-data="{ mengunggah: false, persen: 0 }"
                            x-on:livewire-upload-start="mengunggah = true; persen = 0"
                            x-on:livewire-upload-progress="persen = $event.detail.progress"
                            x-on:livewire-upload-finish="mengunggah = false"
                            x-on:livewire-upload-error="mengunggah = false"
                            x-on:livewire-upload-cancel="mengunggah = false">
                            <x-file-upload name="fileMedia"
                                :label="$formMode === 'edit'
                                    ? 'Ganti berkas (opsional) — video MP4/WEBM maks. ' . (MediaDisplay::MAKS_VIDEO_KB / 1024) . ' MB, foto JPG/PNG/WEBP maks. ' . (MediaDisplay::MAKS_FOTO_KB / 1024) . ' MB'
                                    : 'Berkas — video MP4/WEBM maks. ' . (MediaDisplay::MAKS_VIDEO_KB / 1024) . ' MB, foto JPG/PNG/WEBP maks. ' . (MediaDisplay::MAKS_FOTO_KB / 1024) . ' MB'"
                                accept="video/mp4,video/webm,image/jpeg,image/png,image/webp"
                                :required="$formMode === 'create'" loading-text="" />
                            <div x-show="mengunggah" x-cloak class="mt-2">
                                <div class="flex items-center justify-between text-xs text-muted dark:text-gray-400">
                                    <span class="inline-flex items-center gap-1.5"><x-loading size="xs" /> Mengunggah berkas… jangan tutup jendela ini</span>
                                    <span class="font-mono font-semibold text-brand-green" x-text="persen + '%'"></span>
                                </div>
                                <progress max="100" :value="persen"
                                    class="w-full h-2 mt-1 overflow-hidden rounded-full appearance-none bg-brand-green/20 [&::-webkit-progress-bar]:bg-brand-green/20 [&::-webkit-progress-value]:bg-brand-green [&::-webkit-progress-value]:transition-all [&::-moz-progress-bar]:bg-brand-green"></progress>
                            </div>
                            <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                Durasi foto hanya berlaku untuk foto; video selalu diputar sampai habis.
                                Disarankan video MP4 (H.264) resolusi 1920×1080.
                            </p>
                            @if ($formMode === 'edit' && $originalId > 0)
                                <div class="w-64 mt-3 overflow-hidden bg-black rounded-md aspect-video">
                                    @if ($jenisTersimpan === 'VIDEO')
                                        <video src="{{ route('master.media-display.berkas', ['mediaNo' => $originalId]) }}" controls muted preload="metadata"
                                            class="object-contain w-full h-full"></video>
                                    @else
                                        <img src="{{ route('master.media-display.berkas', ['mediaNo' => $originalId]) }}" alt=""
                                            class="object-contain w-full h-full">
                                    @endif
                                </div>
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">Berkas yang tersimpan sekarang.</p>
                            @endif
                        </div>
                    </div>
                </x-border-form>
            </div>

            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex justify-end gap-2">
                    <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" /> Batal</x-secondary-button>
                    <x-primary-button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save,fileMedia">
                        <span wire:loading.remove wire:target="save,fileMedia" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan</span>
                        <span wire:loading.inline-flex wire:target="fileMedia" class="items-center gap-2"><x-loading /> Mengunggah...</span>
                        <span wire:loading.inline-flex wire:target="save" class="items-center gap-2"><x-loading /> Menyimpan...</span>
                    </x-primary-button>
                </div>
            </div>

        </x-dirty-modal-content>
    </x-modal>
</div>

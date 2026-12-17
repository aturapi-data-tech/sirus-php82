<?php
// ╔══════════════════════════════════════════════════════════════════════╗
// ║  DETAIL KAMAR — lapis 3 halaman Master Kamar                        ║
// ║  master-kamar/kamar/⚡detail-kamar.blade.php                         ║
// ╚══════════════════════════════════════════════════════════════════════╝
//
// Semua ubah data kamar ada DI SINI, langsung di layar (tanpa modal Edit):
//   Data Kamar   nama (simpan saat pindah kolom / Enter) · kelas (simpan saat dipilih)
//   Tarif Kamar  kamar · perawatan · pelayanan umum (simpan saat pindah kolom / Enter)
//   Mapping      satu bingkai per sistem: Aplicares BPJS · SIRS Kemenkes · Location SATUSEHAT
//                (kode dipilih dari referensi online → langsung tersimpan; PENGIRIMAN ke
//                SIRS & Aplicares lewat tab masing-masing → Daftarkan / Samakan / Selaraskan Semua)
//   Tempat Tidur tambah / edit / hapus bed (modal bed/⚡master-bed-actions)
// Status aktif & hapus kamar diteruskan ke kamar/⚡master-kamar-actions (event).
// Dipasang kamar/⚡master-kamar dengan wire:key per kamar; segar ulang lewat event master.kamar.saved.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use App\Support\CakupanLocationKamar;
use App\Support\Kamar\TempatTidurKamar;
use App\Http\Traits\BPJS\AplicaresTrait;
use App\Http\Traits\SIRS\SirsTrait;
use App\Http\Traits\SATUSEHAT\LocationTrait;

new class extends Component {
    use AplicaresTrait, SirsTrait, LocationTrait;

    #[Locked]
    public string $roomId = '';

    /** Isian Data Kamar yang bisa diubah langsung: room_name, class_id */
    public array $formKamar = ['room_name' => '', 'class_id' => ''];

    /** Tarif kamar: room_price, perawatan_price, common_service */
    public array $tarifKamar = ['room_price' => 0, 'perawatan_price' => 0, 'common_service' => 0];

    public array $beds = [];
    public array $kelasList = [];

    // ─── Referensi online untuk memilih kode mapping ───
    public array $aplicList = [];
    public string $aplicError = '';
    public array $sirsList = [];
    public string $sirsError = '';

    public function mount(string $roomId): void
    {
        $this->roomId = $roomId;
        $this->kelasList = DB::table('rsmst_class')
            ->select('class_id', 'class_desc')
            ->orderBy('class_id')
            ->get()
            ->map(fn($row) => (array) $row)
            ->toArray();
        $this->muatUlang();
    }

    protected function rules(): array
    {
        return [
            'formKamar.room_name' => 'required|string|max:25',
            'formKamar.class_id' => 'required|exists:rsmst_class,class_id',
            'tarifKamar.room_price' => 'required|integer|min:0',
            'tarifKamar.perawatan_price' => 'required|integer|min:0',
            'tarifKamar.common_service' => 'required|integer|min:0',
        ];
    }

    protected function messages(): array
    {
        return [
            'formKamar.room_name.required' => ':attribute wajib diisi.',
            'formKamar.room_name.max' => ':attribute maksimal :max karakter.',
            'formKamar.class_id.required' => ':attribute wajib diisi.',
            'formKamar.class_id.exists' => ':attribute tidak ditemukan.',
            'tarifKamar.room_price.required' => ':attribute wajib diisi.',
            'tarifKamar.room_price.integer' => ':attribute harus angka bulat.',
            'tarifKamar.room_price.min' => ':attribute minimal :min.',
            'tarifKamar.perawatan_price.required' => ':attribute wajib diisi.',
            'tarifKamar.perawatan_price.integer' => ':attribute harus angka bulat.',
            'tarifKamar.perawatan_price.min' => ':attribute minimal :min.',
            'tarifKamar.common_service.required' => ':attribute wajib diisi.',
            'tarifKamar.common_service.integer' => ':attribute harus angka bulat.',
            'tarifKamar.common_service.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formKamar.room_name' => 'Nama Kamar',
            'formKamar.class_id' => 'Kelas',
            'tarifKamar.room_price' => 'Tarif Kamar',
            'tarifKamar.perawatan_price' => 'Tarif Perawatan',
            'tarifKamar.common_service' => 'Pelayanan Umum',
        ];
    }

    /** Data kamar langsung dari DB (bangsal & kelas ikut untuk judul). */
    #[Computed]
    public function kamar()
    {
        $kolomRoomUuid = Schema::hasColumn('rsmst_rooms', 'room_uuid') ? 'r.room_uuid' : 'NULL';

        return DB::table(DB::raw('rsmst_rooms r'))
            ->leftJoin(DB::raw('rsmst_class c'), 'r.class_id', '=', 'c.class_id')
            ->leftJoin(DB::raw('rsmst_bangsals b'), 'r.bangsal_id', '=', 'b.bangsal_id')
            ->where('r.room_id', $this->roomId)
            ->selectRaw("r.room_id, r.room_name, r.class_id, c.class_desc, b.bangsal_name, r.aplic_kodekelas, r.sirs_id_tt, r.sirs_id_t_tt,
                r.room_price, r.perawatan_price, r.common_service, r.active_status, {$kolomRoomUuid} AS room_uuid")
            ->first();
    }

    private function muatUlang(): void
    {
        unset($this->kamar);
        $kamar = $this->kamar;
        if (!$kamar) {
            return;
        }
        $this->formKamar = [
            'room_name' => (string) ($kamar->room_name ?? ''),
            'class_id' => (string) ($kamar->class_id ?? ''),
        ];
        $this->tarifKamar = [
            'room_price' => (int) ($kamar->room_price ?? 0),
            'perawatan_price' => (int) ($kamar->perawatan_price ?? 0),
            'common_service' => (int) ($kamar->common_service ?? 0),
        ];
        $this->beds = DB::table('rsmst_beds')
            ->select('bed_no', 'bed_desc')
            ->where('room_id', $this->roomId)
            ->orderBy('bed_no')
            ->get()
            ->map(fn($row) => (array) $row)
            ->toArray();
    }

    /** Simpan satu kolom rsmst_rooms milik kamar ini, lalu kabari daftar kamar & breadcrumb. */
    private function simpanKolom(string $kolom, $nilai, string $pesan): void
    {
        DB::table('rsmst_rooms')->where('room_id', $this->roomId)->update([$kolom => $nilai]);
        unset($this->kamar);
        $this->dispatch('toast', type: 'success', message: $pesan);
        $this->dispatch('master.kamar.saved', entity: 'kamar', roomId: $this->roomId);
    }

    // =========================================================
    // DATA KAMAR & TARIF — simpan per kolom
    // =========================================================

    public function updatedFormKamar($value, string $key): void
    {
        Gate::authorize('master.kamar.ubah');
        if (!in_array($key, ['room_name', 'class_id'], true)) {
            return;
        }
        $this->validateOnly("formKamar.{$key}");

        if ($key === 'room_name') {
            $this->simpanKolom('room_name', trim((string) $value), 'Nama kamar tersimpan.');
        } else {
            $this->simpanKolom('class_id', (int) $value, 'Kelas kamar tersimpan.');
        }
        CakupanLocationKamar::lupakan();
    }

    public function updatedTarifKamar($value, string $key): void
    {
        Gate::authorize('master.kamar.ubah');
        if (!in_array($key, ['room_price', 'perawatan_price', 'common_service'], true)) {
            return;
        }
        $this->validateOnly("tarifKamar.{$key}");
        $this->simpanKolom($key, (int) $value, 'Tarif kamar tersimpan.');
    }

    // =========================================================
    // MAPPING APLICARES BPJS
    // =========================================================

    #[Authorize('master.kamar.ubah')]
    public function tarikReferensiAplicares(): void
    {
        $this->aplicList = [];
        $this->aplicError = '';
        try {
            $respons = $this->referensiKamar()->getOriginalContent();
            $daftar = $respons['response']['list'] ?? ($respons['list'] ?? ($respons['data'] ?? []));
            $this->aplicList = is_array($daftar) ? array_values($daftar) : [];
            if (empty($this->aplicList)) {
                $this->aplicError = 'Respons kosong dari Aplicares.';
            }
        } catch (\Throwable $error) {
            $this->aplicError = $error->getMessage();
        }
    }

    public function labelKelasAplicares(?string $kodeKelas): string
    {
        return TempatTidurKamar::LABEL_KELAS_APLICARES[strtoupper(trim((string) ($kodeKelas ?? '')))] ?? '';
    }

    #[Authorize('master.kamar.ubah')]
    public function pilihKodeAplicares(string $kodeKelas): void
    {
        $kodeKelas = trim($kodeKelas);
        if ($kodeKelas === '' || mb_strlen($kodeKelas) > 10) {
            return;
        }
        $this->aplicList = [];
        $this->simpanKolom('aplic_kodekelas', $kodeKelas, "Kode Aplicares {$kodeKelas} tersimpan.");
    }

    // =========================================================
    // MAPPING SIRS KEMENKES
    // =========================================================

    public function labelTipeSirs(?string $idTt): string
    {
        return TempatTidurKamar::LABEL_TIPE_SIRS[(string) ($idTt ?? '')] ?? '';
    }

    #[Authorize('master.kamar.ubah')]
    public function tarikReferensiSirs(): void
    {
        $this->sirsList = [];
        $this->sirsError = '';
        try {
            $respons = $this->sirsRefTempaTidur()->getOriginalContent();
            $daftar = $respons['tempat_tidur'] ?? ($respons['response'] ?? ($respons['data'] ?? []));
            $this->sirsList = is_array($daftar) ? array_values($daftar) : [];
            if (empty($this->sirsList)) {
                $this->sirsError = 'Respons kosong dari SIRS.';
            }
        } catch (\Throwable $error) {
            $this->sirsError = $error->getMessage();
        }
    }

    #[Authorize('master.kamar.ubah')]
    public function pilihTipeSirs(string $idTt): void
    {
        $idTt = trim($idTt);
        if ($idTt === '' || mb_strlen($idTt) > 5) {
            return;
        }
        $this->sirsList = [];
        $this->simpanKolom('sirs_id_tt', $idTt, "Tipe TT SIRS {$idTt} tersimpan.");
    }

    // =========================================================
    // MAPPING SATUSEHAT — Location kamar (room_uuid)
    // =========================================================

    /**
     * Daftarkan kamar sebagai Location SATUSEHAT → room_uuid (lokasi Encounter Rawat Inap).
     * Idempoten: cari dulu lewat identifier bisnis (room_id); bila belum ada baru createLocation.
     */
    #[Authorize('master.kamar.ubah')]
    public function daftarkanLocationKamar(): void
    {
        $kamar = $this->kamar;
        $namaKamar = trim((string) ($kamar->room_name ?? ''));
        if (!$kamar || $namaKamar === '') {
            $this->dispatch('toast', type: 'warning', message: 'Isi Nama Kamar dulu sebelum daftarkan Location.');
            return;
        }

        try {
            $this->initializeSatuSehat();
            $organizationId = $this->organizationId ?: config('satusehat.organization_id');

            $pencarian = $this->searchLocation(['identifier' => "http://sys-ids.kemkes.go.id/location/{$organizationId}|{$this->roomId}"]);
            $uuidDitemukan = collect($pencarian['entry'] ?? [])->pluck('resource.id')->first();

            $uuid = $uuidDitemukan;
            if (empty($uuid)) {
                $respons = $this->createLocation([
                    'name' => $namaKamar,
                    'description' => 'Kamar Rawat Inap ' . $namaKamar,
                    'identifier' => $this->roomId,
                    'physical_type_code' => 'bd',
                    'physical_type_display' => 'Bed',
                    'organization_id' => $organizationId,
                ]);
                $uuid = $respons['id'] ?? null;
            }

            if (empty($uuid)) {
                $this->dispatch('toast', type: 'error', message: 'Gagal mendapatkan UUID Location dari SATUSEHAT.');
                return;
            }

            $this->simpanKolom('room_uuid', $uuid, ($uuidDitemukan ? 'UUID Location ditemukan' : 'Location baru dibuat') . ": {$uuid}");
            CakupanLocationKamar::lupakan();
        } catch (\Throwable $error) {
            $this->dispatch('toast', type: 'error', message: 'Daftar Location kamar gagal: ' . $error->getMessage());
        }
    }

    // =========================================================
    // STATUS, HAPUS KAMAR & TEMPAT TIDUR — diteruskan ke komponen actions
    // =========================================================

    #[Authorize('master.kamar.ubah')]
    public function toggleActiveRoom(): void
    {
        $this->dispatch('master.kamar.toggleActiveRoom', roomId: $this->roomId);
    }

    #[Authorize('master.kamar.hapus')]
    public function requestDeleteKamar(): void
    {
        $this->dispatch('master.kamar.deleteKamar', roomId: $this->roomId);
    }

    #[Authorize('master.kamar.tambah')]
    public function openCreateBed(): void
    {
        $this->dispatch('master.kamar.openCreateBed', roomId: $this->roomId);
    }

    #[Authorize('master.kamar.ubah')]
    public function openEditBed(string $bedNo): void
    {
        $this->dispatch('master.kamar.openEditBed', bedNo: $bedNo, roomId: $this->roomId);
    }

    #[Authorize('master.kamar.hapus')]
    public function requestDeleteBed(string $bedNo): void
    {
        $this->dispatch('master.kamar.deleteBed', bedNo: $bedNo, roomId: $this->roomId);
    }

    #[On('master.kamar.saved')]
    public function afterSaved(string $entity, string $roomId = ''): void
    {
        if (in_array($entity, ['kamar', 'bed'], true) && ($roomId === '' || $roomId === $this->roomId)) {
            $this->muatUlang();
        }
    }
};
?>

<div class="flex flex-col flex-1 min-h-0">
    @php $kamar = $this->kamar; @endphp
    @if ($kamar)
        @php
            $bolehUbah = auth()->user()->can('master.kamar.ubah');
            $labelSirs = $this->labelTipeSirs($kamar->sirs_id_tt);
            $kodeAplicares = trim($kamar->aplic_kodekelas ?? '');
            $labelAplicares = $this->labelKelasAplicares($kodeAplicares);
            $kelasRs = $kamar->class_desc ?? 'Kelas ' . $kamar->class_id;
        @endphp
        <div class="flex flex-col flex-1 min-h-0 overflow-y-auto bg-canvas border shadow-sm border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">

            {{-- ══ JUDUL KAMAR + status aktif + hapus ══ --}}
            <div class="flex flex-wrap items-start justify-between gap-3 px-6 py-5 border-b border-hairline dark:border-gray-700">
                <div class="min-w-0">
                    <div class="text-2xl font-semibold leading-tight text-ink dark:text-white">{{ $kamar->room_name }}</div>
                    <div class="flex flex-wrap items-center gap-2 mt-1.5 text-xs text-muted dark:text-gray-400">
                        <span class="font-mono">{{ $kamar->room_id }}</span>
                        <span>{{ $kamar->bangsal_name }}</span>
                        <span>Kelas RS: {{ $kelasRs }}</span>
                        @include('pages.master.master-kamar.kamar.kode-integrasi-kamar', ['room' => $kamar])
                    </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    @if ($bolehUbah)
                        <x-toggle :current="(string) $kamar->active_status" trueValue="1" falseValue="0" wireClick="toggleActiveRoom()">
                            {{ (string) $kamar->active_status === '1' ? 'Aktif' : 'Non Aktif' }}
                        </x-toggle>
                    @else
                        <x-badge :variant="(string) $kamar->active_status === '1' ? 'success' : 'gray'">{{ (string) $kamar->active_status === '1' ? 'Aktif' : 'Non Aktif' }}</x-badge>
                    @endif
                    @can('master.kamar.hapus')
                        <x-action-delete action="requestDeleteKamar()" title="Hapus Kamar" message="Yakin hapus kamar {{ $kamar->room_name }}?" />
                    @endcan
                </div>
            </div>

            <div class="p-6 space-y-6">

                {{-- ══ BARIS 1: DATA KAMAR · TARIF ══ --}}
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    {{-- Data Kamar --}}
                    <div class="p-5 border rounded-xl border-hairline dark:border-gray-700">
                        <div class="mb-4 ds-caption-up">Data Kamar</div>
                        <div class="space-y-4">
                            <div class="grid items-center grid-cols-3 gap-3">
                                <div class="text-sm text-muted dark:text-gray-400">ID Kamar</div>
                                <div class="col-span-2">
                                    <x-text-input :value="$kamar->room_id" class="w-full font-mono" disabled readonly />
                                </div>
                            </div>
                            <div class="grid items-center grid-cols-3 gap-3">
                                <div class="text-sm text-muted dark:text-gray-400">Bangsal</div>
                                <div class="col-span-2">
                                    <x-text-input :value="$kamar->bangsal_name" class="w-full" disabled readonly />
                                </div>
                            </div>
                            <div class="grid items-start grid-cols-3 gap-3">
                                <div class="pt-2 text-sm text-muted dark:text-gray-400">Nama Kamar</div>
                                <div class="col-span-2">
                                    <x-text-input wire:model.blur="formKamar.room_name" maxlength="25" class="w-full"
                                        x-on:keydown.enter.prevent="$el.blur()"
                                        :error="$errors->has('formKamar.room_name')" :disabled="!$bolehUbah" />
                                    <x-input-error :messages="$errors->get('formKamar.room_name')" class="mt-1" />
                                </div>
                            </div>
                            <div class="grid items-start grid-cols-3 gap-3">
                                <div class="pt-2 text-sm text-muted dark:text-gray-400">Kelas RS</div>
                                <div class="col-span-2">
                                    <x-select-input wire:model.live="formKamar.class_id" :error="$errors->has('formKamar.class_id')" :disabled="!$bolehUbah">
                                        <option value="">— Pilih Kelas —</option>
                                        @foreach ($kelasList as $kelas)
                                            <option value="{{ $kelas['class_id'] }}">{{ $kelas['class_desc'] }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('formKamar.class_id')" class="mt-1" />
                                </div>
                            </div>
                        </div>
                        <p class="mt-3 text-[11px] text-muted-soft dark:text-gray-500">Nama tersimpan saat pindah kolom atau Enter; kelas tersimpan saat dipilih. Status aktif di kanan atas.</p>
                    </div>

                    {{-- Tarif --}}
                    <div class="p-5 border rounded-xl border-hairline dark:border-gray-700">
                        <div class="mb-4 ds-caption-up">Tarif Kamar</div>
                        <div class="space-y-4">
                            @foreach (['room_price' => 'Kamar', 'perawatan_price' => 'Perawatan', 'common_service' => 'Pelayanan Umum'] as $kolomTarif => $labelTarif)
                                <div class="grid items-start grid-cols-3 gap-3">
                                    <div class="pt-2 text-sm text-muted dark:text-gray-400">{{ $labelTarif }}</div>
                                    <div class="col-span-2">
                                        <x-text-input-number wire:model="tarifKamar.{{ $kolomTarif }}" wire:key="tarif-{{ $kolomTarif }}-{{ $roomId }}"
                                            x-on:keydown.enter.prevent="$el.blur()" class="w-full" :disabled="!$bolehUbah" />
                                        <x-input-error :messages="$errors->get('tarifKamar.' . $kolomTarif)" class="mt-1" />
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <p class="mt-3 text-[11px] text-muted-soft dark:text-gray-500">Tersimpan otomatis saat pindah kolom atau Enter.</p>
                    </div>
                </div>

                {{-- ══ BARIS 2: MAPPING — satu bingkai per sistem ══ --}}
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">

                    {{-- Aplicares BPJS --}}
                    <div class="flex flex-col p-5 border rounded-xl border-hairline dark:border-gray-700">
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <div class="ds-caption-up">Mapping Aplicares BPJS</div>
                            <x-badge :variant="$kodeAplicares !== '' ? 'success' : 'warning'">{{ $kodeAplicares !== '' ? 'Terpetakan' : 'Belum' }}</x-badge>
                        </div>
                        <div class="px-3 py-2 mb-4 text-xs border rounded-lg border-hairline-soft bg-surface-soft text-muted dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-400">
                            Kamar <span class="font-semibold text-ink dark:text-white">{{ $kamar->room_name }}</span>
                            · Kelas RS <span class="font-semibold text-ink dark:text-white">{{ $kelasRs }}</span>
                        </div>
                        <x-input-label value="Kode Kelas BPJS" />
                        <x-text-input :value="$kodeAplicares !== '' ? $kodeAplicares . ($labelAplicares !== '' ? ' — ' . $labelAplicares : '') : ''"
                            class="w-full mt-1 font-mono" placeholder="Belum dipilih" disabled readonly />
                        @if ($kodeAplicares !== '' && $labelAplicares === '')
                            <p class="mt-1 text-[11px] italic text-amber-700 dark:text-amber-400">Kode ini tidak dikenal di daftar kelas Aplicares.</p>
                        @endif
                        @if ($bolehUbah)
                            <x-secondary-button type="button" wire:click="tarikReferensiAplicares" wire:loading.attr="disabled" wire:target="tarikReferensiAplicares" class="justify-center w-full mt-3">
                                <x-loading size="xs" wire:loading wire:target="tarikReferensiAplicares" />
                                <x-ikon nama="muat-ulang" wire:loading.remove wire:target="tarikReferensiAplicares" />
                                Pilih dari Referensi Aplicares
                            </x-secondary-button>
                        @endif
                        @if ($aplicError)
                            <p class="mt-2 text-xs text-red-600 dark:text-red-400">{{ $aplicError }}</p>
                        @endif
                        @if (!empty($aplicList))
                            <div class="mt-2 overflow-y-auto border divide-y rounded-lg max-h-48 border-blue-200 divide-gray-100 dark:border-blue-700 dark:divide-gray-700">
                                @foreach ($aplicList as $row)
                                    <x-ghost-button wire:click="pilihKodeAplicares('{{ $row['kodekelas'] ?? '' }}')" wire:key="aplic-{{ $row['kodekelas'] ?? $loop->index }}"
                                        class="w-full !justify-between !rounded-none !px-3 !py-2 !text-xs hover:!bg-blue-50 dark:hover:!bg-blue-900/20">
                                        <span class="font-mono font-bold text-blue-700 dark:text-blue-300">{{ $row['kodekelas'] ?? '-' }}</span>
                                        <span class="text-muted dark:text-gray-400">{{ $row['namakelas'] ?? '' }}</span>
                                    </x-ghost-button>
                                @endforeach
                            </div>
                        @endif
                        <p class="mt-auto pt-3 text-[11px] text-muted dark:text-gray-400">
                            Kode tersimpan begitu dipilih. Data yang sudah terdaftar di BPJS bisa dilihat di tab <strong>Aplicares BPJS</strong>.
                        </p>
                    </div>

                    {{-- SIRS Kemenkes --}}
                    <div class="flex flex-col p-5 border rounded-xl border-hairline dark:border-gray-700">
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <div class="ds-caption-up">Mapping SIRS Kemenkes</div>
                            <x-badge :variant="trim($kamar->sirs_id_tt ?? '') !== '' ? 'success' : 'warning'">{{ trim($kamar->sirs_id_tt ?? '') !== '' ? 'Terpetakan' : 'Belum' }}</x-badge>
                        </div>
                        <div class="px-3 py-2 mb-4 text-xs border rounded-lg border-hairline-soft bg-surface-soft text-muted dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-400">
                            Kamar <span class="font-semibold text-ink dark:text-white">{{ $kamar->room_name }}</span>
                            · Kelas RS <span class="font-semibold text-ink dark:text-white">{{ $kelasRs }}</span>
                        </div>
                        <x-input-label value="Tipe Tempat Tidur (id_tt)" />
                        <x-text-input :value="trim($kamar->sirs_id_tt ?? '') !== '' ? $kamar->sirs_id_tt . ($labelSirs !== '' ? ' — ' . $labelSirs : '') : ''"
                            class="w-full mt-1 font-mono" placeholder="Belum dipilih" disabled readonly />
                        @if (trim($kamar->sirs_id_tt ?? '') !== '' && $labelSirs === '')
                            <p class="mt-1 text-[11px] italic text-amber-700 dark:text-amber-400">id_tt ini tidak dikenal di referensi SIRS.</p>
                        @endif
                        <x-input-label value="ID Record SIRS (id_t_tt)" class="mt-3" />
                        <x-text-input :value="$kamar->sirs_id_t_tt" class="w-full mt-1 font-mono" placeholder="Terisi otomatis saat sinkron" disabled readonly />
                        @if ($bolehUbah)
                            <x-secondary-button type="button" wire:click="tarikReferensiSirs" wire:loading.attr="disabled" wire:target="tarikReferensiSirs" class="justify-center w-full mt-3">
                                <x-loading size="xs" wire:loading wire:target="tarikReferensiSirs" />
                                <x-ikon nama="muat-ulang" wire:loading.remove wire:target="tarikReferensiSirs" />
                                Pilih dari Referensi SIRS
                            </x-secondary-button>
                        @endif
                        @if ($sirsError)
                            <p class="mt-2 text-xs text-red-600 dark:text-red-400">{{ $sirsError }}</p>
                        @endif
                        @if (!empty($sirsList))
                            <div class="mt-2 overflow-y-auto border divide-y rounded-lg max-h-48 border-green-200 divide-gray-100 dark:border-green-700 dark:divide-gray-700">
                                @foreach ($sirsList as $row)
                                    <x-ghost-button wire:click="pilihTipeSirs('{{ $row['kode_tt'] ?? '' }}')" wire:key="sirs-{{ $row['kode_tt'] ?? $loop->index }}"
                                        class="w-full !justify-between !rounded-none !px-3 !py-2 !text-xs hover:!bg-green-50 dark:hover:!bg-green-900/20">
                                        <span class="font-mono font-bold text-green-700 dark:text-green-300">{{ $row['kode_tt'] ?? '-' }}</span>
                                        <span class="text-muted dark:text-gray-400">{{ $row['nama_tt'] ?? '-' }}</span>
                                    </x-ghost-button>
                                @endforeach
                            </div>
                        @endif
                        <p class="mt-auto pt-3 text-[11px] text-muted dark:text-gray-400">
                            Tipe tersimpan begitu dipilih. Pengiriman ke SIRS lewat tab <strong>SIRS Kemenkes</strong> (Daftarkan / Samakan / Selaraskan Semua).
                        </p>
                    </div>

                    {{-- SATUSEHAT Location --}}
                    <div class="flex flex-col p-5 border rounded-xl border-hairline dark:border-gray-700">
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <div class="ds-caption-up">Location SATUSEHAT</div>
                            <x-badge :variant="trim($kamar->room_uuid ?? '') !== '' ? 'success' : 'danger'">{{ trim($kamar->room_uuid ?? '') !== '' ? 'Terdaftar' : 'Belum' }}</x-badge>
                        </div>
                        <div class="px-3 py-2 mb-4 text-xs border rounded-lg border-hairline-soft bg-surface-soft text-muted dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-400">
                            Kamar <span class="font-semibold text-ink dark:text-white">{{ $kamar->room_name }}</span>
                            · Kelas RS <span class="font-semibold text-ink dark:text-white">{{ $kelasRs }}</span>
                        </div>
                        <x-input-label value="Room UUID (Location)" />
                        <x-text-input :value="$kamar->room_uuid" class="w-full mt-1 font-mono text-xs" placeholder="Belum terdaftar" disabled readonly />
                        @if ($bolehUbah && trim($kamar->room_uuid ?? '') === '')
                            <x-secondary-button type="button" wire:click="daftarkanLocationKamar" wire:loading.attr="disabled" wire:target="daftarkanLocationKamar" class="justify-center w-full mt-3">
                                <x-loading size="xs" wire:loading wire:target="daftarkanLocationKamar" />
                                <x-ikon nama="setujui" wire:loading.remove wire:target="daftarkanLocationKamar" />
                                Daftarkan ke SATUSEHAT
                            </x-secondary-button>
                        @endif
                        <p class="mt-auto pt-3 text-[11px] text-muted dark:text-gray-400">
                            UUID ini dipakai sebagai lokasi <span class="font-mono">Encounter</span> Rawat Inap. Nonaktifkan / aktifkan Location lewat tab <strong>SATUSEHAT</strong>.
                        </p>
                    </div>
                </div>

                {{-- ══ BARIS 3: TEMPAT TIDUR ══ --}}
                <div class="p-5 border rounded-xl border-hairline dark:border-gray-700">
                    <div class="flex items-center justify-between mb-4">
                        <div class="ds-caption-up">Tempat Tidur ({{ count($beds) }})</div>
                        @can('master.kamar.tambah')
                            <x-primary-button type="button" wire:click="openCreateBed">
                                <x-ikon nama="tambah" />
                                Tambah Bed
                            </x-primary-button>
                        @endcan
                    </div>
                    @if (empty($beds))
                        <p class="text-sm italic text-muted">Belum ada tempat tidur di kamar ini.</p>
                    @else
                        <div class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach ($beds as $bed)
                                <div wire:key="bed-{{ $bed['bed_no'] }}" class="flex items-center justify-between gap-3 py-2.5">
                                    <div class="flex items-center gap-2 text-sm">
                                        <svg class="w-4 h-4 text-brand-green dark:text-brand-lime shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M5 12c0-2.761 2.686-5 6-5s6 2.239 6 5M5 12c0 2.761 2.686 5 6 5s6-2.239 6-5" />
                                        </svg>
                                        <span class="font-mono font-bold text-ink dark:text-gray-200">{{ $bed['bed_no'] }}</span>
                                        @if (!empty($bed['bed_desc']))
                                            <span class="text-muted dark:text-gray-400">{{ $bed['bed_desc'] }}</span>
                                        @endif
                                    </div>
                                    <div class="flex items-center gap-2">
                                        @can('master.kamar.ubah')
                                            <x-action-edit wire:click="openEditBed('{{ $bed['bed_no'] }}')" />
                                        @endcan
                                        @can('master.kamar.hapus')
                                            <x-action-delete :action="'requestDeleteBed(\'' . $bed['bed_no'] . '\')'"
                                                title="Hapus Bed" :message="'Hapus bed ' . $bed['bed_no'] . '?'" />
                                        @endcan
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

            </div>
        </div>
    @endif
</div>

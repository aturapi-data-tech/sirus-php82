<?php
// ╔══════════════════════════════════════════════════════════════════════╗
// ║  PTO — PEMANTAUAN TERAPI OBAT (program apoteker)                    ║
// ╚══════════════════════════════════════════════════════════════════════╝
//
// Route: /ri/pto → pages::transaksi.ri.pto.pto
//
// Tujuan: apoteker memantau SELURUH terapi obat pasien rawat inap tanpa
// mengganggu e-resep dokter. Data dibaca dari e-resep RI (read-only):
//   rsview_rihdrs.datadaftarri_json → eresepHdr[] (resep 1, 2, 3, ...)
//
// Layout 2 kolom:
//   KIRI  : daftar pasien RI aktif (ri_status = 'I')
//   KANAN : panel terapi (child component pto-terapi) — semua resep + obat

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\JsonKunjunganRITrait;

new class extends Component {
    use WithPagination, JsonKunjunganRITrait;

    public string $search = '';
    public string $filterStatus = 'I'; // '' = Semua, I = Dirawat, P = Pulang
    public int $itemsPerPage = 10;
    public ?int $selectedRihdrNo = null;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilterStatus(): void
    {
        $this->resetPage();
    }

    public function updatedItemsPerPage(): void
    {
        $this->resetPage();
    }

    public function selectPasien(int $rihdrNo): void
    {
        $this->selectedRihdrNo = $rihdrNo;
        $this->dispatch('pto.selectPasien', rihdrNo: $rihdrNo);
    }

    /* --- Pintu Rekonsiliasi Obat (sama dgn titik-3 Daftar RI) --- */
    public function openRekonsiliasiObat(string $riHdrNo): void
    {
        $this->dispatch('rekonsiliasi-obat-ri.open', riHdrNo: $riHdrNo);
    }

    /* --- Daftar pasien RI aktif --- */
    #[Computed]
    public function pasiens()
    {
        // Kolom di sini = yang DITAMPILKAN daftar + yang dipakai filter/urut. CLOB JSON
        // TIDAK di sini — dibaca di bawah hanya untuk baris halaman aktif (CLOB di query
        // besar memicu ORA-01555 saat kunjungan lain disimpan, kasus Pelayanan RJ 2026-10-26).
        $query = DB::table('rsview_rihdrs as rv')
            ->selectRaw("
                rv.rihdr_no,
                rv.reg_no,
                rv.reg_name,
                rv.sex,
                rv.address,
                rv.dr_name,
                rv.bangsal_name,
                rv.room_name,
                to_char(rv.birth_date,'dd/mm/yyyy') as birth_date,
                to_char(rv.entry_date,'dd/mm/yyyy hh24:mi') as entry_date_display,
                to_char(rv.exit_date,'dd/mm/yyyy hh24:mi') as exit_date_display,
                rv.ri_status
            ");

        if ($this->filterStatus !== '') {
            $query->where(DB::raw("NVL(rv.ri_status,'I')"), $this->filterStatus);
        } else {
            // "Semua" = hanya Dirawat (I) + Pulang (P); exclude status lain (batal, dll.)
            $query->whereIn(DB::raw("NVL(rv.ri_status,'I')"), ['I', 'P']);
        }

        if (trim($this->search) !== '' && mb_strlen(trim($this->search)) >= 2) {
            $keyword = mb_strtoupper(trim($this->search));
            $search = trim($this->search);
            $query->where(function ($subQuery) use ($keyword, $search) {
                if (ctype_digit($search)) {
                    $subQuery->orWhere('rv.reg_no', 'like', "%{$search}%");
                }
                $subQuery->orWhereRaw('UPPER(rv.reg_name) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(rv.dr_name) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(rv.bed_no) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('UPPER(rv.room_name) LIKE ?', ["%{$keyword}%"]);
                $subQuery->orWhereRaw('UPPER(rv.reg_no) LIKE ?', ["%{$keyword}%"]);
                // Nomor panjang baru dicari mulai 7 karakter, supaya No RM / No transaksi tidak ikut cocok ke potongan nomor lain.
                if (mb_strlen($keyword) >= 7) {
                    $subQuery->orWhereRaw('UPPER(rv.vno_sep) LIKE ?', ["%{$keyword}%"]);
                    $subQuery->orWhereRaw(
                        'EXISTS (SELECT 1 FROM rsmst_pasiens p WHERE p.reg_no = rv.reg_no
                            AND (p.nik_bpjs LIKE ? OR p.nokartu_bpjs LIKE ? OR p.no_jkn LIKE ?))',
                        ["%{$keyword}%", "%{$keyword}%", "%{$keyword}%"],
                    );
                }
            });
        }

        // Pasien masih dirawat (exit null) di atas, lalu yang baru pulang, lalu admission terbaru
        $query->orderByRaw('rv.exit_date DESC NULLS FIRST')->orderByRaw('rv.entry_date DESC');

        $paginator = $query->paginate($this->itemsPerPage);

        // CLOB JSON hanya untuk baris halaman ini. Gagal sekaligus → ambil ulang per baris.
        $jsonPerRiHdrNo = $this->bacaJsonKunjunganRI($paginator->getCollection()->pluck('rihdr_no')->all());

        // Hitung jumlah resep per pasien dari JSON (resep terkirim & draft)
        $paginator->getCollection()->transform(function ($row) use ($jsonPerRiHdrNo) {
            $jumlahResep = 0;
            $dpjpList = [];
            try {
                $jsonRaw = $jsonPerRiHdrNo[$row->rihdr_no] ?? '';
                $data = $jsonRaw !== '' ? json_decode($jsonRaw, true) : null;
                if (is_array($data)) {
                    $jumlahResep = count($data['eresepHdr'] ?? []);
                    // DPJP + level dokter (sama seperti Daftar RI)
                    foreach ($data['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [] as $dokterLeveling) {
                        if (! empty($dokterLeveling['drName'])) {
                            $level = $dokterLeveling['levelDokter'] ?? '';
                            $dpjpList[] = [
                                'drName' => $dokterLeveling['drName'],
                                'level'  => $level === 'RawatGabung' ? 'Rawat Gabung' : $level,
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                // abaikan JSON rusak
            }
            $row->jumlah_resep = $jumlahResep;
            $row->dpjp_list = $dpjpList;
            $st = $row->ri_status ?: 'I';
            $row->status_text = $st === 'P' ? 'Pulang' : 'Dirawat';
            $row->status_variant = $st === 'P' ? 'gray' : 'success';
            return $row;
        });

        return $paginator;
    }

};
?>

<div>
    <x-page-title
        title="Pemantauan Terapi Obat (PTO)"
        subtitle="Pantau seluruh terapi obat pasien rawat inap dari e-resep — khusus apoteker" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-2 pb-6 space-y-6">

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 flex-1 min-h-0">

                {{-- ── KIRI: DAFTAR PASIEN RI AKTIF ──────────────────── --}}
                <div class="flex flex-col min-h-0">
                    {{-- Toolbar --}}
                    <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <x-text-input type="text" wire:model.live.debounce.300ms="search"
                                placeholder="Cari No RM / Nama / NIK / No BPJS / No SEP / Kamar / Dokter..." class="block flex-1 min-w-0" />
                            <div class="w-28 shrink-0">
                                <x-select-input wire:model.live="filterStatus">
                                    <option value="I">Dirawat</option>
                                    <option value="P">Pulang</option>
                                    <option value="">Semua</option>
                                </x-select-input>
                            </div>
                            <span class="text-sm text-muted dark:text-gray-400 shrink-0 whitespace-nowrap">
                                {{ $this->pasiens->total() }} pasien
                                @if ($filterStatus === 'I') dirawat
                                @elseif ($filterStatus === 'P') pulang
                                @endif
                            </span>
                            <div class="w-20 shrink-0">
                                <x-select-input wire:model.live="itemsPerPage">
                                    <option value="10">10</option>
                                    <option value="15">15</option>
                                    <option value="20">20</option>
                                    <option value="30">30</option>
                                </x-select-input>
                            </div>
                        </div>
                    </div>

                    {{-- Tabel pasien --}}
                    <div class="flex flex-col flex-1 min-h-0 bg-canvas border border-hairline shadow-sm rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                        <div class="flex-1 min-h-0 px-3 overflow-x-auto overflow-y-auto rounded-t-2xl">
                            <table class="w-full min-w-full text-sm border-separate border-spacing-y-2">
                                <tbody>
                                    @forelse ($this->pasiens as $pasien)
                                        @php $isActive = $selectedRihdrNo === (int) $pasien->rihdr_no; @endphp
                                        <tr wire:key="pto-pasien-{{ $pasien->rihdr_no }}"
                                            wire:click="selectPasien({{ (int) $pasien->rihdr_no }})"
                                            class="cursor-pointer transition rounded-2xl shadow-sm ring-1 ring-hairline dark:ring-gray-700
                                           {{ $isActive
                                               ? 'bg-green-50 dark:bg-emerald-900/15 ring-2 ring-brand-green/50 border-l-4 border-brand-green'
                                               : 'bg-canvas dark:bg-gray-900 hover:shadow-lg hover:bg-surface-soft dark:hover:bg-gray-800' }}">
                                            <td class="px-4 py-3 align-top rounded-l-2xl">
                                                <div class="grid grid-cols-2 gap-x-4 gap-y-1">
                                                    {{-- Kolom kiri: Identitas + Lokasi --}}
                                                    <x-list.identitas-pasien class="min-w-0"
                                                        :regNo="$pasien->reg_no"
                                                        :nama="$pasien->reg_name"
                                                        :sex="$pasien->sex"
                                                        :tglLahir="$pasien->birth_date"
                                                        :alamat="$pasien->address">
                                                        <div class="text-sm font-semibold text-blue-600 dark:text-blue-400 leading-tight mt-1">{{ $pasien->bangsal_name ?? '-' }}</div>
                                                        <div class="text-sm text-body dark:text-gray-300 leading-tight">
                                                            {{ $pasien->room_name ?? '-' }}
                                                        </div>
                                                    </x-list.identitas-pasien>

                                                    {{-- Kolom kanan: DPJP / Penerima / Masuk --}}
                                                    <div class="min-w-0">
                                                        @if (! empty($pasien->dpjp_list))
                                                            <div class="text-sm text-muted-soft mt-0.5">DPJP:</div>
                                                            @foreach ($pasien->dpjp_list as $dokterLeveling)
                                                                <div class="text-sm text-body dark:text-gray-200 leading-tight">
                                                                    {{ $dokterLeveling['drName'] }}
                                                                    @if ($dokterLeveling['level']) <span class="text-sm text-muted">({{ $dokterLeveling['level'] }})</span> @endif
                                                                </div>
                                                            @endforeach
                                                        @endif
                                                        <div class="text-xs italic text-muted dark:text-gray-400 mt-0.5">Penerima: {{ $pasien->dr_name ?? '-' }}</div>
                                                        <div class="text-sm text-muted dark:text-gray-400">
                                                            Masuk: {{ $pasien->entry_date_display ?? '-' }}
                                                            @if ($pasien->exit_date_display) · Keluar: {{ $pasien->exit_date_display }} @endif
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-4 py-3 align-top text-right rounded-r-2xl whitespace-nowrap">
                                                <div class="flex flex-col items-end gap-1.5">
                                                    <x-badge :variant="$pasien->status_variant">{{ $pasien->status_text }}</x-badge>
                                                    <x-badge :variant="$pasien->jumlah_resep > 0 ? 'info' : 'gray'">
                                                        {{ $pasien->jumlah_resep }} resep
                                                    </x-badge>

                                                    {{-- Titik-3 aksi — @click.stop supaya klik menu tidak ikut memilih baris
                                                         (re-render baris bakal menutup dropdown Alpine-nya). --}}
                                                    @can('ri.emr.rekonsiliasiObat')
                                                        <div @click.stop class="mt-0.5">
                                                            <x-dropdown width="w-[300px]" :melayang="true">
                                                                <x-slot name="trigger">
                                                                    <x-secondary-button type="button" class="p-2.5">
                                                                        <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20">
                                                                            <path
                                                                                d="M6 10a2 2 0 11-4 0 2 2 0 014 0zM12 10a2 2 0 11-4 0 2 2 0 014 0zM16 12a2 2 0 100-4 2 2 0 000 4z" />
                                                                        </svg>
                                                                    </x-secondary-button>
                                                                </x-slot>

                                                                <x-slot name="content">
                                                                    <x-dropdown-link href="#"
                                                                        wire:click.prevent="openRekonsiliasiObat('{{ $pasien->rihdr_no }}')"
                                                                        class="px-3 py-2 text-sm rounded-lg bg-cyan-50 hover:bg-cyan-100 dark:bg-cyan-900/20">
                                                                        <div class="flex items-start gap-2 text-left">
                                                                            <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor"
                                                                                viewBox="0 0 24 24" stroke-width="2">
                                                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                                                    d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                                                            </svg>
                                                                            <span class="min-w-0">
                                                                                <span class="block font-semibold">Rekonsiliasi Obat</span>
                                                                                <span class="block text-xs font-normal text-muted dark:text-gray-400">Obat Bawaan Pasien</span>
                                                                            </span>
                                                                        </div>
                                                                    </x-dropdown-link>
                                                                </x-slot>
                                                            </x-dropdown>
                                                        </div>
                                                    @endcan
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td class="px-5 py-10 text-center text-muted dark:text-gray-400">
                                                Tidak ada pasien rawat inap aktif.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <div class="sticky bottom-0 z-10 px-4 py-3 bg-canvas border-t border-hairline rounded-b-2xl dark:bg-gray-900 dark:border-gray-700">
                            {{ $this->pasiens->links() }}
                        </div>
                    </div>
                </div>

                {{-- ── KANAN: PANEL TERAPI (child) ───────────────────── --}}
                <div class="flex flex-col min-h-0">
                    <livewire:pages::transaksi.ri.pto.pto-terapi wire:key="pto-terapi" />
                </div>

            </div>

            {{-- Modal Rekonsiliasi Obat (Farmasi) — listen ke event rekonsiliasi-obat-ri.open --}}
            <livewire:pages::transaksi.ri.rekonsiliasi-obat-ri.rekonsiliasi-obat-ri wire:key="rekonsiliasi-obat-ri" />
        </div>
    </div>
</div>

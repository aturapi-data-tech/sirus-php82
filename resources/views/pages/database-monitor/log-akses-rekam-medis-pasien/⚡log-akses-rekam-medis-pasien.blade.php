<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use App\Support\AksesRekamMedisPasien;
use Carbon\Carbon;

/*
 * LOG AKSES REKAM MEDIS PASIEN — riwayat setiap kejadian fitur /rekam-medis-saya
 * (RSTXN_LOG_AKSES_RMS, DDL docs/ddl-akses-rekam-medis-pasien.sql bagian A2).
 * Diisi oleh AksesRekamMedisPasien::catatLog(). Termasuk kejadian yang tidak menjadi permintaan:
 * kena batas percobaan, salah ketik tgl lahir di link, link kedaluwarsa/asing dicoba dibuka.
 * HANYA BACA: bukti audit, sengaja tanpa tombol hapus (pola Log Cetak).
 */
new class extends Component {
    use WithPagination;

    #[Url(as: 'q', history: true)]
    public string $search = '';

    #[Url(as: 'kejadian', history: true)]
    public string $filterKejadian = '';

    #[Url(as: 'from', history: true)]
    public string $dateFrom = '';

    #[Url(as: 'to', history: true)]
    public string $dateTo = '';

    #[Url(as: 'pp', history: true)]
    public int $perPage = 25;

    public function mount(): void
    {
        if (empty($this->dateFrom)) {
            $this->dateFrom = now()->format('d/m/Y');
        }
        if (empty($this->dateTo)) {
            $this->dateTo = now()->format('d/m/Y');
        }
    }

    public function updating($name): void
    {
        if (in_array($name, ['search', 'filterKejadian', 'dateFrom', 'dateTo', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'filterKejadian']);
        $this->dateFrom = now()->format('d/m/Y');
        $this->dateTo = now()->format('d/m/Y');
        $this->resetPage();
    }

    /** Isian dd/mm/yyyy → Y-m-d; tak valid / setengah diketik → hari ini. */
    private function tanggalQuery(string $isian): string
    {
        $isian = trim($isian);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $isian, $bagian) && checkdate((int) $bagian[2], (int) $bagian[1], (int) $bagian[3])) {
            return sprintf('%04d-%02d-%02d', $bagian[3], $bagian[2], $bagian[1]);
        }
        return now()->format('Y-m-d');
    }

    public function with(): array
    {
        if (!AksesRekamMedisPasien::logTerpasang()) {
            return ['tabelAda' => false, 'rows' => collect(), 'jumlahMencurigakan' => 0];
        }

        $query = DB::table(AksesRekamMedisPasien::TABEL_LOG . ' as lg')
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'lg.reg_no')
            ->select(
                'lg.log_no', 'lg.kejadian', 'lg.akses_no', 'lg.reg_no', 'lg.nik', 'lg.keterangan',
                'lg.user_name', 'lg.ip_address', 'lg.user_agent', 'ps.reg_name',
                DB::raw("to_char(lg.log_date, 'DD/MM/YYYY HH24:MI:SS') as log_date_str"),
            )
            ->where('lg.log_date', '>=', Carbon::parse($this->tanggalQuery($this->dateFrom))->startOfDay())
            ->where('lg.log_date', '<', Carbon::parse($this->tanggalQuery($this->dateTo))->addDay()->startOfDay());

        $jumlahMencurigakan = (int) (clone $query)->whereIn('lg.kejadian', AksesRekamMedisPasien::LOG_MENCURIGAKAN)->count();

        if ($this->filterKejadian === 'MENCURIGAKAN') {
            $query->whereIn('lg.kejadian', AksesRekamMedisPasien::LOG_MENCURIGAKAN);
        } elseif (array_key_exists($this->filterKejadian, AksesRekamMedisPasien::LABEL_LOG)) {
            $query->where('lg.kejadian', $this->filterKejadian);
        }

        if (filled(trim($this->search))) {
            $keyword = '%' . mb_strtoupper(trim($this->search)) . '%';
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->orWhereRaw('UPPER(ps.reg_name) LIKE ?', [$keyword])
                    ->orWhere('lg.reg_no', 'like', $keyword)
                    ->orWhere('lg.nik', 'like', $keyword)
                    ->orWhere('lg.ip_address', 'like', $keyword)
                    ->orWhereRaw('UPPER(lg.keterangan) LIKE ?', [$keyword])
                    ->orWhereRaw('UPPER(lg.user_name) LIKE ?', [$keyword]);
            });
        }

        return [
            'tabelAda' => true,
            'rows' => $query->orderByDesc('lg.log_date')->orderByDesc('lg.log_no')->paginate($this->perPage),
            'jumlahMencurigakan' => $jumlahMencurigakan,
        ];
    }
};
?>

<div>
    <x-page-title title="Log Akses Rekam Medis Pasien"
        subtitle="Jejak setiap permintaan, persetujuan, dan percobaan membuka link rekam medis oleh pasien" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            @if (!$tabelAda)
                <div class="p-4 mt-4 text-sm text-amber-800 border border-amber-200 rounded-xl bg-amber-50 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-900/50">
                    Tabel <span class="font-mono">RSTXN_LOG_AKSES_RMS</span> belum dipasang di database ini — kejadian
                    belum tercatat. Jalankan <span class="font-mono">docs/ddl-akses-rekam-medis-pasien.sql</span> bagian A2.
                </div>
            @else
                {{-- TOOLBAR --}}
                <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="w-full sm:flex-1">
                            <x-input-label value="Pencarian" class="sr-only" />
                            <x-text-input wire:model.live.debounce.400ms="search" type="search" class="block w-full mt-1"
                                placeholder="Cari nama, No RM, NIK, IP, keterangan, petugas" />
                        </div>
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Kejadian" />
                            <div class="mt-1 sm:w-60">
                                <x-select-input wire:model.live="filterKejadian">
                                    <option value="">Semua kejadian</option>
                                    <option value="MENCURIGAKAN">Hanya yang mencurigakan</option>
                                    @foreach (\App\Support\AksesRekamMedisPasien::LABEL_LOG as $kodeKejadian => $labelKejadian)
                                        <option value="{{ $kodeKejadian }}">{{ $labelKejadian }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                        </div>
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Dari Tgl" />
                            <div class="mt-1 sm:w-40">
                                <x-text-input type="text" wire:model.live="dateFrom" placeholder="dd/mm/yyyy" />
                            </div>
                        </div>
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Sampai Tgl" />
                            <div class="mt-1 sm:w-40">
                                <x-text-input type="text" wire:model.live="dateTo" placeholder="dd/mm/yyyy" />
                            </div>
                        </div>
                        <div class="flex items-center gap-2 ml-auto">
                            <x-toolbar-refresh-reset :label="null" />
                            <div class="w-20">
                                <x-select-input wire:model.live="perPage" title="Per halaman">
                                    <option value="25">25</option>
                                    <option value="50">50</option>
                                    <option value="100">100</option>
                                    <option value="200">200</option>
                                </x-select-input>
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 mt-3">
                        <span class="inline-flex items-center gap-2 px-3 py-1 text-xs font-semibold rounded-full text-body bg-canvas dark:bg-gray-800 dark:text-gray-300">
                            Total kejadian <span class="font-bold">{{ number_format($rows->total()) }}</span>
                        </span>
                        <span @class([
                            'inline-flex items-center gap-2 px-3 py-1 text-xs font-semibold rounded-full',
                            'text-red-700 bg-red-50 dark:bg-red-900/30 dark:text-red-300' => $jumlahMencurigakan > 0,
                            'text-body bg-canvas dark:bg-gray-800 dark:text-gray-300' => $jumlahMencurigakan === 0,
                        ])>
                            Mencurigakan <span class="font-bold">{{ number_format($jumlahMencurigakan) }}</span>
                        </span>
                    </div>
                </div>

                {{-- TABEL --}}
                <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex-1 min-h-0 overflow-auto rounded-t-2xl">
                        <table class="w-full text-sm table-fixed">
                            <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800">
                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                    <th class="px-4 py-3 w-[16%]">Waktu / Asal</th>
                                    <th class="px-4 py-3 w-[20%]">Kejadian</th>
                                    <th class="px-4 py-3 w-[22%]">Pasien</th>
                                    <th class="px-4 py-3 w-[42%]">Keterangan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                @forelse ($rows as $row)
                                    <tr wire:key="log-akses-rm-{{ $row->log_no }}" class="align-top hover:bg-surface-soft dark:hover:bg-gray-800">
                                        <td class="px-4 py-2">
                                            <div class="font-mono text-xs text-ink dark:text-gray-100">{{ $row->log_date_str }}</div>
                                            <div class="font-mono text-xs text-muted dark:text-gray-400">IP {{ $row->ip_address ?: '-' }}</div>
                                            @if (filled($row->user_name))
                                                <div class="text-xs font-semibold text-body dark:text-gray-300">{{ $row->user_name }}</div>
                                            @else
                                                <div class="text-xs text-muted dark:text-gray-400">dari pasien (publik)</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            <x-badge variant="{{ in_array($row->kejadian, \App\Support\AksesRekamMedisPasien::LOG_MENCURIGAKAN, true) ? 'danger' : 'gray' }}">
                                                {{ \App\Support\AksesRekamMedisPasien::LABEL_LOG[$row->kejadian] ?? $row->kejadian }}
                                            </x-badge>
                                            @if (filled($row->akses_no))
                                                <div class="mt-1 font-mono text-xs text-muted dark:text-gray-400">Permintaan #{{ $row->akses_no }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            @if (filled($row->reg_no))
                                                <div class="font-semibold break-words text-ink dark:text-gray-100">{{ $row->reg_name ?: '-' }}</div>
                                                <div class="font-mono text-xs text-muted dark:text-gray-400">No RM {{ $row->reg_no }}</div>
                                            @endif
                                            @if (filled($row->nik))
                                                <div class="font-mono text-xs text-muted dark:text-gray-400">NIK {{ $row->nik }}</div>
                                            @endif
                                            @if (blank($row->reg_no) && blank($row->nik))
                                                <div class="text-xs text-muted dark:text-gray-400">—</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            <div class="text-sm break-words text-body dark:text-gray-300">{{ $row->keterangan ?: '-' }}</div>
                                            @if (filled($row->user_agent))
                                                <div class="mt-0.5 text-xs break-words text-muted-soft dark:text-gray-500">{{ \Illuminate\Support\Str::limit($row->user_agent, 120) }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="px-4 py-10 text-sm text-center text-muted dark:text-gray-400">
                                            Belum ada kejadian pada rentang tanggal ini.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="px-4 py-3 border-t border-hairline dark:border-gray-700">
                        {{ $rows->links() }}
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>

<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/*
 * LOG CETAK — siapa mencetak apa, kapan (RSTXN_LOG_CETAKS, DDL docs/ddl-log-cetak.sql).
 * Diisi otomatis oleh App\Support\LogCetak lewat Pdf::loadView. Halaman ini HANYA BACA:
 * log cetak adalah bukti audit, sengaja tanpa tombol hapus.
 */
new class extends Component {
    use WithPagination;

    #[Url(as: 'q', history: true)]
    public string $search = '';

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
        if (in_array($name, ['search', 'dateFrom', 'dateTo', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['search']);
        $this->dateFrom = now()->format('d/m/Y');
        $this->dateTo = now()->format('d/m/Y');
        $this->resetPage();
    }

    /** Isian dd/mm/yyyy → Y-m-d; tak valid / setengah diketik → hari ini. */
    private function tanggalQuery(string $isian): string
    {
        $isian = trim($isian);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $isian, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        return now()->format('Y-m-d');
    }

    private function tabelTerpasang(): bool
    {
        try {
            return (int) DB::selectOne("SELECT COUNT(*) AS jumlah FROM user_tables WHERE table_name = 'RSTXN_LOG_CETAKS'")->jumlah > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    public function with(): array
    {
        if (!$this->tabelTerpasang()) {
            return ['tabelAda' => false, 'rows' => collect(), 'jumlahPencetak' => 0];
        }

        $query = DB::table('rstxn_log_cetaks')
            ->select(
                'log_no', 'user_login', 'user_name', 'judul', 'kode_formulir', 'view_cetak', 'sumber',
                'reg_no', 'reg_name', 'ref_key', 'ref_no', 'ip_address',
                DB::raw("to_char(log_date, 'DD/MM/YYYY HH24:MI:SS') as log_date_str"),
            )
            ->where('log_date', '>=', Carbon::parse($this->tanggalQuery($this->dateFrom))->startOfDay())
            ->where('log_date', '<', Carbon::parse($this->tanggalQuery($this->dateTo))->addDay()->startOfDay());

        if (filled(trim($this->search))) {
            $keyword = '%' . mb_strtolower(trim($this->search)) . '%';
            $query->where(function ($subQuery) use ($keyword) {
                foreach (['judul', 'user_name', 'user_login', 'reg_no', 'reg_name', 'ref_no', 'kode_formulir', 'view_cetak', 'sumber', 'ip_address'] as $kolom) {
                    $subQuery->orWhereRaw('LOWER(' . $kolom . ') LIKE ?', [$keyword]);
                }
            });
        }

        $jumlahPencetak = (int) (clone $query)->reorder()->select(DB::raw('COUNT(DISTINCT user_name) AS jumlah'))->value('jumlah');

        return [
            'tabelAda' => true,
            'rows' => $query->orderByDesc('log_date')->orderByDesc('log_no')->paginate($this->perPage),
            'jumlahPencetak' => $jumlahPencetak,
        ];
    }
};
?>

<div>
    <x-page-title title="Log Cetak"
        subtitle="Jejak setiap PDF yang dibuat: siapa mencetak, dokumen apa, pasien siapa, kapan" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            @if (!$tabelAda)
                <div class="p-4 mt-4 text-sm text-amber-800 border border-amber-200 rounded-xl bg-amber-50 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-900/50">
                    Tabel <span class="font-mono">RSTXN_LOG_CETAKS</span> belum dipasang di database ini — cetakan
                    belum tercatat. Jalankan <span class="font-mono">docs/ddl-log-cetak.sql</span>.
                </div>
            @else
                {{-- TOOLBAR --}}
                <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="w-full sm:flex-1">
                            <x-input-label value="Pencarian" class="sr-only" />
                            <x-text-input wire:model.live.debounce.400ms="search" type="search" class="block w-full mt-1"
                                placeholder="Cari judul, user, No RM, nama pasien, kode formulir, IP" />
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
                            Total cetak <span class="font-bold">{{ number_format($rows->total()) }}</span>
                        </span>
                        <span class="inline-flex items-center gap-2 px-3 py-1 text-xs font-semibold rounded-full text-body bg-canvas dark:bg-gray-800 dark:text-gray-300">
                            Pencetak <span class="font-bold">{{ number_format($jumlahPencetak) }}</span>
                        </span>
                    </div>
                </div>

                {{-- TABEL --}}
                <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex-1 min-h-0 overflow-auto rounded-t-2xl">
                        <table class="w-full text-sm table-fixed">
                            <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800">
                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                    <th class="px-4 py-3 w-[16%]">Waktu / Pencetak</th>
                                    <th class="px-4 py-3 w-[30%]">Dokumen</th>
                                    <th class="px-4 py-3 w-[22%]">Pasien</th>
                                    <th class="px-4 py-3 w-[32%]">Sumber</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                @forelse ($rows as $row)
                                    <tr wire:key="log-cetak-{{ $row->log_no }}" class="align-top hover:bg-surface-soft dark:hover:bg-gray-800">
                                        <td class="px-4 py-2">
                                            <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row->log_date_str }}</div>
                                            <div class="font-semibold text-ink dark:text-gray-100">{{ $row->user_name ?: ($row->user_login ?: '-') }}</div>
                                            <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row->ip_address ?: '-' }}</div>
                                        </td>
                                        <td class="px-4 py-2">
                                            <div class="font-semibold break-words text-ink dark:text-gray-100">{{ $row->judul ?: '(tanpa judul)' }}</div>
                                            @if (filled($row->kode_formulir))
                                                <x-badge variant="gray">{{ $row->kode_formulir }}</x-badge>
                                            @endif
                                            <div class="mt-0.5 font-mono text-xs break-all text-muted dark:text-gray-400">{{ $row->view_cetak }}</div>
                                        </td>
                                        <td class="px-4 py-2">
                                            @if (filled($row->reg_no) || filled($row->reg_name))
                                                <div class="font-semibold text-ink dark:text-gray-100">{{ $row->reg_name ?: '-' }}</div>
                                                <div class="font-mono text-xs text-muted dark:text-gray-400">No RM {{ $row->reg_no ?: '-' }}</div>
                                            @else
                                                <div class="text-xs text-muted dark:text-gray-400">—</div>
                                            @endif
                                            @if (filled($row->ref_no))
                                                <div class="font-mono text-xs text-muted dark:text-gray-400">{{ $row->ref_key }} {{ $row->ref_no }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            <div class="font-mono text-xs break-all text-body dark:text-gray-300">{{ $row->sumber ?: '-' }}</div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="px-4 py-10 text-sm text-center text-muted dark:text-gray-400">
                                            Belum ada cetakan pada rentang tanggal ini.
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

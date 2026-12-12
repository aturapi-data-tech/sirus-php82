<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\DB;
use App\Support\AksesRekamMedisPasien;

/*
 * AKSES REKAM MEDIS PASIEN — antrean persetujuan Manager Medis atas permintaan publik
 * /rekam-medis-saya (RSTXN_AKSES_RM_PASIENS, DDL docs/ddl-akses-rekam-medis-pasien.sql).
 * Aturan & alasan pengaman: App\Support\AksesRekamMedisPasien.
 *
 * Belum ada gateway WA (keputusan user 12/12/2026): setelah disetujui, link tampil SEKALI di
 * halaman ini untuk disalin petugas ke WA pasien — ke nomor MASTER pasien, bukan nomor isian.
 * Link tidak bisa ditampilkan ulang (yang tersimpan hanya hash); bila hilang → Buat Ulang Link.
 */
new class extends Component {
    use WithPagination;

    #[Url(as: 'status', history: true)]
    public string $filterStatus = AksesRekamMedisPasien::STATUS_MENUNGGU;

    #[Url(as: 'q', history: true)]
    public string $search = '';

    #[Url(as: 'pp', history: true)]
    public int $perPage = 25;

    /** Link yang baru dibuat — hanya di layar petugas ini, dikosongkan saat ditutup. */
    public string $linkBaru = '';
    public string $linkBaruPasien = '';
    public string $linkBaruNomorWa = '';

    public function updating($name): void
    {
        if (in_array($name, ['search', 'filterStatus', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['search']);
        $this->filterStatus = AksesRekamMedisPasien::STATUS_MENUNGGU;
        $this->resetPage();
    }

    private function namaPetugas(): string
    {
        $pengguna = auth()->user();

        return (string) AksesRekamMedisPasien::potong($pengguna?->myuser_name ?: $pengguna?->name, 100);
    }

    /** Buat token baru untuk baris berstatus $statusBoleh; kembalikan true bila berhasil. */
    private function catatLogPetugas(string $kejadian, int $aksesNo, ?string $keterangan = null): void
    {
        AksesRekamMedisPasien::catatLog($kejadian, [
            'akses_no' => $aksesNo,
            'reg_no' => DB::table(AksesRekamMedisPasien::TABEL)->where('akses_no', $aksesNo)->value('reg_no'),
            'keterangan' => $keterangan,
        ]);
    }

    private function terbitkanLink(int $aksesNo, array $statusBoleh, array $kolomTambahan = []): bool
    {
        $token = AksesRekamMedisPasien::buatToken();
        $sekarang = AksesRekamMedisPasien::sekarang();

        $jumlahDiubah = DB::table(AksesRekamMedisPasien::TABEL)
            ->where('akses_no', $aksesNo)
            ->whereIn('status', $statusBoleh)
            ->update(array_merge([
                'status' => AksesRekamMedisPasien::STATUS_DISETUJUI,
                'token_hash' => AksesRekamMedisPasien::hash($token),
                'token_batas_date' => $sekarang->copy()->addHours(AksesRekamMedisPasien::JAM_BATAS_LINK),
            ], $kolomTambahan));

        if ($jumlahDiubah !== 1) {
            $this->dispatch('toast', type: 'error', message: 'Status permintaan sudah berubah. Muat ulang daftar.');
            return false;
        }

        $pasien = DB::table(AksesRekamMedisPasien::TABEL . ' as ak')
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'ak.reg_no')
            ->where('ak.akses_no', $aksesNo)
            ->select('ps.reg_no', 'ps.reg_name', 'ps.phone')
            ->first();

        $this->linkBaru = route('rekam-medis-saya.lihat', ['token' => $token]);
        $this->linkBaruPasien = trim(($pasien->reg_name ?? '') . ' · No RM ' . ($pasien->reg_no ?? '-'));
        $this->linkBaruNomorWa = (string) ($pasien->phone ?? '');

        return true;
    }

    #[Authorize('casemix.akses-rekam-medis-pasien.setujui')]
    public function setujui(int $aksesNo): void
    {
        if ($this->terbitkanLink($aksesNo, [AksesRekamMedisPasien::STATUS_MENUNGGU], [
            'putus_user' => $this->namaPetugas(),
            'putus_date' => AksesRekamMedisPasien::sekarang(),
        ])) {
            $this->catatLogPetugas(AksesRekamMedisPasien::LOG_DISETUJUI, $aksesNo, 'Link berlaku ' . AksesRekamMedisPasien::JAM_BATAS_LINK . ' jam bila belum dibuka');
            $this->dispatch('toast', type: 'success', message: 'Permintaan disetujui. Salin link dan kirim ke WA pasien.');
        }
    }

    /** Link hilang / belum terkirim / kedaluwarsa sebelum dibuka → token baru, link lama mati. */
    #[Authorize('casemix.akses-rekam-medis-pasien.setujui')]
    public function buatUlangLink(int $aksesNo): void
    {
        if ($this->terbitkanLink($aksesNo, [AksesRekamMedisPasien::STATUS_DISETUJUI])) {
            $this->catatLogPetugas(AksesRekamMedisPasien::LOG_LINK_DIBUAT_ULANG, $aksesNo, 'Link sebelumnya tidak berlaku');
            $this->dispatch('toast', type: 'success', message: 'Link baru dibuat. Link sebelumnya tidak berlaku lagi.');
        }
    }

    #[Authorize('casemix.akses-rekam-medis-pasien.setujui')]
    public function tolak(int $aksesNo): void
    {
        if ($this->ubahStatus($aksesNo, [AksesRekamMedisPasien::STATUS_MENUNGGU], AksesRekamMedisPasien::STATUS_DITOLAK, 'Permintaan ditolak.')) {
            $this->catatLogPetugas(AksesRekamMedisPasien::LOG_DITOLAK, $aksesNo);
        }
    }

    #[Authorize('casemix.akses-rekam-medis-pasien.setujui')]
    public function cabut(int $aksesNo): void
    {
        if ($this->ubahStatus($aksesNo, [AksesRekamMedisPasien::STATUS_DISETUJUI, AksesRekamMedisPasien::STATUS_DIBUKA], AksesRekamMedisPasien::STATUS_DICABUT, 'Akses dicabut. Link tidak dapat dibuka lagi.')) {
            $this->catatLogPetugas(AksesRekamMedisPasien::LOG_DICABUT, $aksesNo);
        }
    }

    private function ubahStatus(int $aksesNo, array $statusBoleh, string $statusBaru, string $pesan): bool
    {
        $jumlahDiubah = DB::table(AksesRekamMedisPasien::TABEL)
            ->where('akses_no', $aksesNo)
            ->whereIn('status', $statusBoleh)
            ->update([
                'status' => $statusBaru,
                'putus_user' => $this->namaPetugas(),
                'putus_date' => AksesRekamMedisPasien::sekarang(),
            ]);

        if ($jumlahDiubah !== 1) {
            $this->dispatch('toast', type: 'error', message: 'Status permintaan sudah berubah. Muat ulang daftar.');
            return false;
        }

        $this->dispatch('toast', type: 'success', message: $pesan);
        return true;
    }

    public function tutupLinkBaru(): void
    {
        $this->reset(['linkBaru', 'linkBaruPasien', 'linkBaruNomorWa']);
    }

    public function with(): array
    {
        if (!AksesRekamMedisPasien::tabelTerpasang()) {
            return ['tabelAda' => false, 'rows' => collect(), 'jumlahMenunggu' => 0];
        }

        $query = DB::table(AksesRekamMedisPasien::TABEL . ' as ak')
            ->leftJoin('rsmst_pasiens as ps', 'ps.reg_no', '=', 'ak.reg_no')
            ->select(
                'ak.akses_no', 'ak.nik', 'ak.tgl_lahir', 'ak.no_wa_isian', 'ak.reg_no', 'ak.status', 'ak.keterangan',
                'ak.minta_ip', 'ak.putus_user', 'ak.buka_ip', 'ak.buka_ua',
                'ps.reg_name', 'ps.phone',
                DB::raw("to_char(ak.minta_date, 'dd/mm/yyyy hh24:mi:ss') as minta_date_str"),
                DB::raw("to_char(ak.putus_date, 'dd/mm/yyyy hh24:mi') as putus_date_str"),
                DB::raw("to_char(ak.buka_date, 'dd/mm/yyyy hh24:mi:ss') as buka_date_str"),
                DB::raw("to_char(ak.token_batas_date, 'yyyy-mm-dd hh24:mi:ss') as token_batas_date"),
                DB::raw("to_char(ak.token_batas_date, 'dd/mm/yyyy hh24:mi') as token_batas_str"),
                DB::raw("to_char(ak.buka_batas_date, 'yyyy-mm-dd hh24:mi:ss') as buka_batas_date"),
            );

        if ($this->filterStatus !== 'SEMUA') {
            $query->where('ak.status', $this->filterStatus);
        }

        if (filled(trim($this->search))) {
            $keyword = '%' . mb_strtoupper(trim($this->search)) . '%';
            $query->where(function ($subQuery) use ($keyword) {
                $subQuery->orWhereRaw('UPPER(ps.reg_name) LIKE ?', [$keyword])
                    ->orWhere('ak.reg_no', 'like', $keyword)
                    ->orWhere('ak.nik', 'like', $keyword)
                    ->orWhere('ak.no_wa_isian', 'like', $keyword);
            });
        }

        return [
            'tabelAda' => true,
            'rows' => $query->orderByDesc('ak.minta_date')->orderByDesc('ak.akses_no')->paginate($this->perPage),
            'jumlahMenunggu' => DB::table(AksesRekamMedisPasien::TABEL)->where('status', AksesRekamMedisPasien::STATUS_MENUNGGU)->count(),
        ];
    }
};
?>

<div>
    <x-page-title title="Akses Rekam Medis Pasien"
        subtitle="Persetujuan permintaan pasien melihat rekam medisnya sendiri lewat link (aktif 10 menit setelah dibuka)" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            @if (!$tabelAda)
                <div class="p-4 mt-4 text-sm text-amber-800 border border-amber-200 rounded-xl bg-amber-50 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-900/50">
                    Tabel <span class="font-mono">RSTXN_AKSES_RM_PASIENS</span> belum dipasang di database ini.
                    Jalankan <span class="font-mono">docs/ddl-akses-rekam-medis-pasien.sql</span>.
                </div>
            @else
                @if ($linkBaru !== '')
                    <div wire:key="panel-link-baru" x-data="{ tersalin: false }"
                        class="p-4 mt-4 border rounded-xl border-brand-green/40 bg-emerald-50 dark:bg-emerald-900/20">
                        <div class="text-sm font-semibold text-ink dark:text-gray-100">Link untuk {{ $linkBaruPasien }}</div>
                        <div class="mt-1 text-sm text-body dark:text-gray-300">
                            Kirim ke WhatsApp nomor master pasien:
                            <span class="font-mono font-semibold">{{ $linkBaruNomorWa ?: '(kosong)' }}</span>.
                            Link ini <span class="font-semibold">hanya ditampilkan sekali</span>; bila hilang, pakai Buat Ulang Link.
                        </div>
                        <div class="flex flex-wrap items-center gap-2 mt-3">
                            <div class="flex-1 min-w-[16rem]">
                                <x-text-input type="text" readonly value="{{ $linkBaru }}" class="font-mono" x-on:focus="$el.select()" />
                            </div>
                            <x-primary-button type="button"
                                x-on:click="navigator.clipboard.writeText(@js($linkBaru)); tersalin = true">
                                <x-ikon nama="salin" />
                                <span x-text="tersalin ? 'Tersalin' : 'Salin Link'"></span>
                            </x-primary-button>
                            <x-secondary-button type="button" wire:click="tutupLinkBaru">
                                <x-ikon nama="batal" />
                                Tutup
                            </x-secondary-button>
                        </div>
                    </div>
                @endif

                {{-- TOOLBAR --}}
                <div class="sticky z-30 px-4 py-3 bg-surface-soft border-b border-hairline top-20 dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="w-full sm:flex-1">
                            <x-input-label value="Pencarian" class="sr-only" />
                            <x-text-input wire:model.live.debounce.400ms="search" type="search" class="block w-full mt-1"
                                placeholder="Cari nama, No RM, NIK, nomor WA" />
                        </div>
                        <div class="w-full sm:w-auto">
                            <x-input-label value="Status" />
                            <div class="mt-1 sm:w-48">
                                <x-select-input wire:model.live="filterStatus">
                                    <option value="MENUNGGU">Menunggu</option>
                                    <option value="DISETUJUI">Disetujui (link belum dibuka)</option>
                                    <option value="DIBUKA">Sudah dibuka</option>
                                    <option value="DITOLAK">Ditolak</option>
                                    <option value="DICABUT">Dicabut</option>
                                    <option value="TIDAK_COCOK">Tidak cocok</option>
                                    <option value="SEMUA">Semua</option>
                                </x-select-input>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 ml-auto">
                            <x-toolbar-refresh-reset :label="null" />
                            <div class="w-20">
                                <x-select-input wire:model.live="perPage" title="Per halaman">
                                    <option value="25">25</option>
                                    <option value="50">50</option>
                                    <option value="100">100</option>
                                </x-select-input>
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 mt-3">
                        <span class="inline-flex items-center gap-2 px-3 py-1 text-xs font-semibold rounded-full text-body bg-canvas dark:bg-gray-800 dark:text-gray-300">
                            Menunggu persetujuan <span class="font-bold">{{ number_format($jumlahMenunggu) }}</span>
                        </span>
                    </div>
                </div>

                {{-- TABEL --}}
                <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex-1 min-h-0 overflow-auto rounded-t-2xl">
                        <table class="w-full text-sm table-fixed">
                            <thead class="sticky top-0 z-10 bg-surface-card dark:bg-gray-800">
                                <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                    <th class="px-4 py-3 w-[16%]">Waktu Minta</th>
                                    <th class="px-4 py-3 w-[22%]">Pasien</th>
                                    <th class="px-4 py-3 w-[18%]">Nomor WA</th>
                                    <th class="px-4 py-3 w-[22%]">Status</th>
                                    <th class="px-4 py-3 w-[22%]">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                @forelse ($rows as $row)
                                    @php
                                        $statusTampil = \App\Support\AksesRekamMedisPasien::statusTampil($row);
                                        $warnaStatus = match ($statusTampil) {
                                            'MENUNGGU' => 'warning',
                                            'DISETUJUI' => 'info',
                                            'DIBUKA' => 'success',
                                            'DITOLAK', 'DICABUT' => 'danger',
                                            default => 'gray',
                                        };
                                    @endphp
                                    <tr wire:key="akses-rm-{{ $row->akses_no }}" class="align-top hover:bg-surface-soft dark:hover:bg-gray-800">
                                        <td class="px-4 py-2">
                                            <div class="font-mono text-xs text-ink dark:text-gray-100">{{ $row->minta_date_str }}</div>
                                            <div class="font-mono text-xs text-muted dark:text-gray-400">IP {{ $row->minta_ip ?: '-' }}</div>
                                        </td>
                                        <td class="px-4 py-2">
                                            @if (filled($row->reg_no))
                                                <div class="font-semibold break-words text-ink dark:text-gray-100">{{ $row->reg_name ?: '-' }}</div>
                                                <div class="font-mono text-xs text-muted dark:text-gray-400">No RM {{ $row->reg_no }}</div>
                                            @else
                                                <div class="text-xs text-muted dark:text-gray-400">Tidak cocok dengan pasien</div>
                                            @endif
                                            <div class="font-mono text-xs text-muted dark:text-gray-400">NIK {{ $row->nik ?: '-' }} · {{ $row->tgl_lahir ?: '-' }}</div>
                                        </td>
                                        <td class="px-4 py-2">
                                            <div class="font-mono text-xs text-body dark:text-gray-300">Isian {{ $row->no_wa_isian ?: '-' }}</div>
                                            @if (filled($row->reg_no))
                                                <div class="font-mono text-xs font-semibold text-ink dark:text-gray-100">Master {{ $row->phone ?: '-' }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            <x-badge variant="{{ $warnaStatus }}">{{ str_replace('_', ' ', $statusTampil) }}</x-badge>
                                            @if (filled($row->keterangan))
                                                <div class="mt-1 text-xs break-words text-muted dark:text-gray-400">{{ $row->keterangan }}</div>
                                            @endif
                                            @if (filled($row->putus_user))
                                                <div class="mt-1 text-xs text-muted dark:text-gray-400">Oleh {{ $row->putus_user }} · {{ $row->putus_date_str }}</div>
                                            @endif
                                            @if ($row->status === 'DISETUJUI')
                                                <div class="mt-1 text-xs text-muted dark:text-gray-400">Berlaku sampai {{ $row->token_batas_str }}</div>
                                            @endif
                                            @if (filled($row->buka_date_str))
                                                <div class="mt-1 text-xs text-muted dark:text-gray-400">Dibuka {{ $row->buka_date_str }} · IP {{ $row->buka_ip ?: '-' }}</div>
                                                <div class="text-xs break-words text-muted-soft dark:text-gray-500">{{ \Illuminate\Support\Str::limit($row->buka_ua, 80) }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2">
                                            @can('casemix.akses-rekam-medis-pasien.setujui')
                                                <div class="flex flex-wrap gap-2">
                                                    @if ($row->status === 'MENUNGGU')
                                                        <x-confirm-button variant="primary" action="setujui({{ (int) $row->akses_no }})"
                                                            title="Setujui permintaan"
                                                            message="Setujui akses rekam medis {{ $row->reg_name }} (No RM {{ $row->reg_no }})? Link akan dikirim ke nomor master {{ $row->phone ?: '(kosong)' }}."
                                                            confirmText="Setujui">
                                                            <x-ikon nama="setujui" />
                                                            Setujui
                                                        </x-confirm-button>
                                                        <x-confirm-button variant="danger-soft" action="tolak({{ (int) $row->akses_no }})"
                                                            title="Tolak permintaan" message="Tolak permintaan akses rekam medis ini?"
                                                            confirmText="Tolak">
                                                            <x-ikon nama="batalkan" />
                                                            Tolak
                                                        </x-confirm-button>
                                                    @endif

                                                    @if ($row->status === 'DISETUJUI')
                                                        <x-confirm-button variant="warning-soft" action="buatUlangLink({{ (int) $row->akses_no }})"
                                                            title="Buat ulang link" message="Link lama langsung tidak berlaku. Buat link baru?"
                                                            confirmText="Buat Ulang">
                                                            <x-ikon nama="muat-ulang" />
                                                            Buat Ulang Link
                                                        </x-confirm-button>
                                                    @endif

                                                    @if (in_array($statusTampil, ['DISETUJUI', 'DIBUKA'], true))
                                                        <x-confirm-button variant="danger-soft" action="cabut({{ (int) $row->akses_no }})"
                                                            title="Cabut akses" message="Link langsung tidak dapat dibuka lagi. Cabut akses?"
                                                            confirmText="Cabut">
                                                            <x-ikon nama="batalkan" />
                                                            Cabut
                                                        </x-confirm-button>
                                                    @endif
                                                </div>
                                            @endcan
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="px-4 py-10 text-sm text-center text-muted dark:text-gray-400">
                                            Tidak ada permintaan pada status ini.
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

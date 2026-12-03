<?php
// resources/views/pages/transaksi/ri/emr-ri/display-pasien/display-pasien-ri.blade.php

use Carbon\Carbon;
use Livewire\Component;
use Livewire\Attributes\On;
use App\Support\Ews\EwsSkor;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;

new class extends Component {
    use EmrRITrait, MasterPasienTrait;

    public ?string $riHdrNo = null;
    /**
     * RINGKASAN kunjungan untuk kartu display — bukan dokumennya. Bentuknya sengaja
     * MENIRU dokumen aslinya supaya blade cukup memakai alias `$ri` seperti sebelumnya.
     */
    public array $ringkas = [];
    public array $dataPasien = [];

    /** Penilaian risiko jatuh terbaru — terisi hanya jika kategori Sedang/Tinggi. */
    public array $resikoJatuhTerakhir = [];

    /** Skor EWS terakhir dari Observasi Lanjutan — tampil bila sudah ada entri berskor. */
    public array $ewsTerakhir = [];

    /** Skrining risiko bunuh diri (C-SSRS) terbaru — terisi jika kategori Rendah/Sedang/Tinggi. */
    public array $resikoBunuhDiriTerakhir = [];

    /** Map Cara Masuk (entry_id => entry_desc) dari rsmst_entrytypes — fallback bila entryDesc view kosong. */
    public array $entryLabels = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->dataPasien = $this->findDataMasterPasien($data['regNo'] ?? '') ?? [];
        $this->ewsTerakhir = EwsSkor::terakhirDari($data['observasi']['observasiLanjutan']['tandaVital'] ?? []) ?? [];
    }

    /**
     * Cegah reload berulang: saat Simpan EMR RI menembak, BANYAK modul (CPPT,
     * penilaian, diagnosa, observasi, askep, dll — ~22 modul) masing-masing dispatch
     * 'refresh-after-ri.saved'. Livewire membundel semuanya dalam satu request →
     * tanpa guard, openDisplay() membaca ulang CLOB pasien belasan kali untuk hasil
     * yang sama. Properti protected tidak di-dehydrate Livewire → otomatis reset ke
     * false tiap request (coalesce = 1x/request).
     */
    protected bool $sudahRefreshRequestIni = false;

    public function openDisplay(string $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }

        $this->riHdrNo = $riHdrNo;

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        // Dokumen dibaca sebagai variabel LOKAL; hanya nilai yang dipakai kartu yang ditahan.
        $this->ringkas = [
            'bangsalDesc' => $data['bangsalDesc'] ?? null,
            'roomDesc'    => $data['roomDesc'] ?? null,
            'entryId'     => $data['entryId'] ?? null,
            'entryDesc'   => $data['entryDesc'] ?? null,
            'entryDate'   => $data['entryDate'] ?? null,
            'klaimId'     => $data['klaimId'] ?? null,
            'riStatus'    => $data['riStatus'] ?? null,
            'sep'         => ['noSep' => $data['sep']['noSep'] ?? null],
            'pengkajianAwalPasienRawatInap' => [
                'levelingDokter' => $data['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [],
            ],
        ];
        $this->muatDariDokumen($data);
        $this->resikoJatuhTerakhir = $this->hitungResikoJatuhTerakhir($data);
        $this->resikoBunuhDiriTerakhir = $this->hitungResikoBunuhDiriTerakhir($data);
        $this->entryLabels = DB::table('rsmst_entrytypes')->pluck('entry_desc', 'entry_id')
            ->mapWithKeys(fn($entryDesc, $entryId) => [(string) $entryId => $entryDesc])->all();
    }

    /**
     * Ambil penilaian risiko jatuh TERAKHIR dari penilaian.resikoJatuh[].
     * "Terakhir" = tglPenilaian paling baru (input manual, bisa diisi mundur —
     * urutan array tidak dijamin kronologis); fallback urutan input.
     * Return kosong jika kategori bukan Sedang/Tinggi → penanda tidak tampil.
     * Sengaja inline per komponen (bukan helper bersama) — struktur JSON tiap
     * modul bisa berubah sendiri-sendiri tanpa saling merusak.
     */
    private function hitungResikoJatuhTerakhir(array $dataEmr): array
    {
        $list = $dataEmr['penilaian']['resikoJatuh'] ?? [];
        $terakhir = null;
        $maxTimestamp = null;
        foreach (is_array($list) ? $list : [] as $entri) {
            try {
                $timestamp = Carbon::createFromFormat('d/m/Y H:i:s', trim($entri['tglPenilaian'] ?? ''))->getTimestamp();
            } catch (\Throwable) {
                $timestamp = null;
            }
            // >= : tanggal sama/tak terparse → entri yang diinput belakangan menang
            if ($terakhir === null || $timestamp === null || $maxTimestamp === null || $timestamp >= $maxTimestamp) {
                $terakhir = $entri;
                $maxTimestamp = $timestamp ?? $maxTimestamp;
            }
        }

        $kategori = $terakhir['resikoJatuh']['kategoriResiko'] ?? '';
        if (!in_array($kategori, ['Sedang', 'Tinggi'], true)) {
            return [];
        }

        return [
            'kategori' => $kategori,
            'metode' => $terakhir['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetode'] ?? '',
            'skor' => (string) ($terakhir['resikoJatuh']['resikoJatuhMetode']['resikoJatuhMetodeScore'] ?? ''),
            'tgl' => $terakhir['tglPenilaian'] ?? '',
        ];
    }

    /**
     * Ambil skrining risiko bunuh diri (C-SSRS) TERAKHIR dari penilaian.resikoBunuhDiri[].
     * Pola sama dgn hitungResikoJatuhTerakhir; return kosong jika kategori
     * bukan Rendah/Sedang/Tinggi → penanda tidak tampil.
     */
    private function hitungResikoBunuhDiriTerakhir(array $dataEmr): array
    {
        $list = $dataEmr['penilaian']['resikoBunuhDiri'] ?? [];
        $terakhir = null;
        $maxTimestamp = null;
        foreach (is_array($list) ? $list : [] as $entri) {
            try {
                $timestamp = Carbon::createFromFormat('d/m/Y H:i:s', trim($entri['tglPenilaian'] ?? ''))->getTimestamp();
            } catch (\Throwable) {
                $timestamp = null;
            }
            // >= : tanggal sama/tak terparse → entri yang diinput belakangan menang
            if ($terakhir === null || $timestamp === null || $maxTimestamp === null || $timestamp >= $maxTimestamp) {
                $terakhir = $entri;
                $maxTimestamp = $timestamp ?? $maxTimestamp;
            }
        }

        $kategori = $terakhir['kategoriResiko'] ?? '';
        if (!in_array($kategori, ['Rendah', 'Sedang', 'Tinggi'], true)) {
            return [];
        }

        return [
            'kategori' => $kategori,
            'skor' => (string) ($terakhir['skorKeparahan'] ?? ''),
            'tgl' => $terakhir['tglPenilaian'] ?? '',
        ];
    }

    public function mount(): void
    {
        $this->openDisplay($this->riHdrNo ?? '');
    }

    /**
     * Reload data setelah ada simpan di EMR RI (penilaian, diagnosa, dll.)
     * supaya info card — termasuk penanda risiko jatuh — langsung ter-update.
     */
    #[On('refresh-after-ri.saved')]
    #[On('administrasi-ri.updated')] // Kasir RI: proses/batal pulang mengubah status → badge ikut berganti
    public function refreshDisplay(): void
    {
        // Reload cukup sekali per request meski event tiba berkali-kali (lihat $sudahRefreshRequestIni).
        if ($this->sudahRefreshRequestIni) {
            return;
        }
        $this->sudahRefreshRequestIni = true;

        $this->openDisplay($this->riHdrNo ?? '');
    }
};
?>

<div>
    @if (!empty($ringkas) && !empty($dataPasien))

        @php
            $pasien = $dataPasien['pasien'] ?? [];
            $ri = $ringkas;

            /* ── Klaim ── */
            $klaim = DB::table('rsmst_klaimtypes')
                ->where('klaim_id', $ri['klaimId'] ?? null)
                ->select('klaim_desc')
                ->first();
            $klaimDesc = $klaim->klaim_desc ?? 'Asuransi Lain';
            $badgeKlaim = match ($ri['klaimId'] ?? '') {
                'UM' => 'green',
                'JM' => 'default',
                'KR' => 'yellow',
                default => 'red',
            };

            /* ── Status RI ── nilai rstxn_rihdrs.ri_status: I Dirawat · P Pulang · F Batal */
            $statusLabel = [
                'I' => 'Dirawat',
                'P' => 'Pulang',
                'F' => 'Batal',
            ];
            $statusColor = [
                'I' => 'bg-brand/10 text-brand border-brand/30',
                'P' => 'bg-surface-soft text-muted border-hairline',
                'F' => 'bg-rose-100 text-rose-700 border-rose-200',
            ];
            $riStatus = $ri['riStatus'] ?? 'I';
            $statusText = $statusLabel[$riStatus] ?? $riStatus;
            $statusClass = $statusColor[$riStatus] ?? 'bg-surface-soft text-muted';

            /* ── Cara Masuk ── (utamanya entryDesc dari view; fallback map rsmst_entrytypes dari $entryLabels) */
            $entryDesc = ($ri['entryDesc'] ?? '') ?: ($entryLabels[$ri['entryId'] ?? ''] ?? '-');

            /* ── Leveling Dokter ── */
            $levelingDokter = $ri['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [];

            /* ── Alamat + RT/RW ── */
            $alamat = trim($pasien['identitas']['alamat'] ?? '');
            $rt = trim($pasien['identitas']['rt'] ?? '');
            $rw = trim($pasien['identitas']['rw'] ?? '');
            $alamatLine = $alamat;
            if ($rt !== '' || $rw !== '') {
                $alamatLine .= " RT {$rt}/RW {$rw}";
            }

            /* ── Tgl lahir ── */
            $tglLahirRaw = $pasien['tglLahir'] ?? '';
            $tglLahirFmt = '-';
            if (!empty($tglLahirRaw)) {
                try {
                    // tglLahir tersimpan dd/mm/yyyy — parse() membacanya m/d/Y (12/09 jadi 9 Des)
                    $tglLahirFmt = \Carbon\Carbon::createFromFormat('d/m/Y', $tglLahirRaw)->format('d/m/Y');
                } catch (\Exception) {
                    $tglLahirFmt = $tglLahirRaw;
                }
            }
            $tempatLahir = trim($pasien['tempatLahir'] ?? '');
            $tglLahirLabel = $tempatLahir !== '' ? "{$tempatLahir}, {$tglLahirFmt}" : $tglLahirFmt;
        @endphp

        {{-- ================================================================
        | CARD UTAMA: Pasien (kiri) + Info Rawat Inap (kanan) dalam 1 card
        ================================================================= --}}
        <div class="px-4 py-3 text-base leading-relaxed border border-hairline rounded-lg bg-canvas dark:bg-gray-900">
            <div class="grid grid-cols-5 gap-x-6 gap-y-2.5">

                {{-- ===== KIRI: Identifikasi Pasien ===== --}}
                <div class="col-span-3 space-y-2 sm:border-r sm:border-hairline dark:sm:border-gray-700 sm:pr-4">
                    {{-- Nama + No RM --}}
                    <div class="flex items-baseline justify-between gap-2">
                        <span class="text-xl font-bold text-ink dark:text-white">
                            {{ $pasien['regName'] ?? '-' }}
                        </span>
                        <span class="font-mono text-base text-muted dark:text-gray-400 shrink-0">
                            {{ $pasien['regNo'] ?? '-' }}
                        </span>
                    </div>

                    {{-- Detail pasien: 2 kolom (demografi | kontak) --}}
                    <div class="grid grid-cols-2 gap-x-4 gap-y-1.5">
                        {{-- Kolom kiri: Demografi --}}
                        <div class="space-y-1">
                            <div>
                                <span class="text-muted">Jenis Kelamin:</span>
                                <span class="ml-1 text-body dark:text-gray-300">
                                    {{ $pasien['jenisKelamin']['jenisKelaminDesc'] ?? '-' }}
                                </span>
                            </div>
                            <div>
                                <span class="text-muted">Umur:</span>
                                <span class="ml-1 text-body dark:text-gray-300">
                                    {{ $pasien['thn'] ?? 0 }} Thn {{ $pasien['bln'] ?? 0 }} Bln {{ $pasien['hari'] ?? 0 }} Hr
                                </span>
                            </div>
                            <div>
                                <span class="text-muted">Tgl Lahir:</span>
                                <span class="ml-1 text-body dark:text-gray-300">{{ $tglLahirLabel }}</span>
                            </div>
                        </div>

                        {{-- Kolom kanan: Kontak & Identitas --}}
                        <div class="space-y-1">
                            @if ($alamatLine !== '')
                                <div class="text-body dark:text-gray-300">📍 {{ $alamatLine }}</div>
                            @endif

                            @if (!empty($pasien['kontak']['nomerTelponSelulerPasien']))
                                <div class="text-body dark:text-gray-300">
                                    📞 {{ $pasien['kontak']['nomerTelponSelulerPasien'] }}
                                </div>
                            @endif

                            <div class="text-xs font-mono text-muted dark:text-gray-400">
                                🆔
                                NIK: {{ $pasien['identitas']['nik'] ?? '-' }}
                                @if (!empty($pasien['identitas']['idbpjs']))
                                    • BPJS: {{ $pasien['identitas']['idbpjs'] }}
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ===== KANAN: Info Rawat Inap (split 2 sub-kolom) ===== --}}
                <div class="col-span-2 grid grid-cols-2 gap-x-4">

                    {{-- ── Sub-kolom KIRI: data RI ── --}}
                    <div class="space-y-2">
                        {{-- Klaim --}}
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="text-muted">Jenis Klaim:</span>
                            <x-badge :badgecolor="$badgeKlaim">{{ $klaimDesc }}</x-badge>
                        </div>

                        {{-- Bangsal / Ruang / Bed --}}
                        <div>
                            <p class="font-semibold text-brand">{{ $ri['bangsalDesc'] ?? '-' }}</p>
                            <p class="text-body dark:text-gray-300">
                                {{ $ri['roomDesc'] ?? '-' }}
                            </p>
                        </div>

                        {{-- Tgl Masuk --}}
                        <div>
                            <span class="text-muted">Tgl Masuk:</span>
                            <span class="ml-1 text-body dark:text-gray-300">{{ $ri['entryDate'] ?? '-' }}</span>
                        </div>
                        {{-- Cara Masuk — sementara disembunyikan (tidak tampil di UI)
                        <div>
                            <span class="text-muted">Cara Masuk:</span>
                            <span class="ml-1 text-body dark:text-gray-300">{{ $entryDesc }}</span>
                        </div>
                        --}}

                        {{-- No. SEP (kalau ada) --}}
                        @if (!empty($ri['sep']['noSep']))
                            <div class="whitespace-nowrap">
                                <span class="text-muted">No. SEP:</span>
                                <span class="ml-1 font-mono text-xs tracking-tight text-body dark:text-gray-300">{{ $ri['sep']['noSep'] }}</span>
                            </div>
                        @endif
                    </div>

                    {{-- ── Sub-kolom KANAN: Status badge + Leveling Dokter ── --}}
                    <div class="space-y-2">
                        {{-- Status (Dirawat / Pulang / dll.) --}}
                        <div class="flex justify-end">
                            <div class="inline-block border rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $statusClass }}">
                                {{ $statusText }}
                            </div>
                        </div>

                        {{-- Penanda Risiko Jatuh — hanya muncul jika penilaian terakhir Sedang/Tinggi --}}
                        @if (!empty($resikoJatuhTerakhir))
                            <div class="flex justify-end">
                                <x-badge :variant="$resikoJatuhTerakhir['kategori'] === 'Tinggi' ? 'danger' : 'warning'" class="gap-1"
                                    title="Penilaian terakhir{{ $resikoJatuhTerakhir['tgl'] ? ' ' . $resikoJatuhTerakhir['tgl'] : '' }}{{ $resikoJatuhTerakhir['metode'] ? ' — ' . $resikoJatuhTerakhir['metode'] : '' }}{{ $resikoJatuhTerakhir['skor'] !== '' ? ' (skor ' . $resikoJatuhTerakhir['skor'] . ')' : '' }}">
                                    <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd"
                                            d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                            clip-rule="evenodd" />
                                    </svg>
                                    Risiko Jatuh {{ $resikoJatuhTerakhir['kategori'] }}
                                </x-badge>
                            </div>
                        @endif

                        {{-- Penanda Risiko Bunuh Diri (C-SSRS) — tampil utk kategori Rendah/Sedang/Tinggi --}}
                        @if (!empty($resikoBunuhDiriTerakhir))
                            <div class="flex justify-end">
                                <x-badge :variant="$resikoBunuhDiriTerakhir['kategori'] === 'Tinggi' ? 'danger' : 'warning'" class="gap-1"
                                    title="Skrining C-SSRS terakhir{{ $resikoBunuhDiriTerakhir['tgl'] ? ' ' . $resikoBunuhDiriTerakhir['tgl'] : '' }}{{ $resikoBunuhDiriTerakhir['skor'] !== '' ? ' (skor keparahan ' . $resikoBunuhDiriTerakhir['skor'] . ')' : '' }}">
                                    <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd"
                                            d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                            clip-rule="evenodd" />
                                    </svg>
                                    Risiko Bunuh Diri {{ $resikoBunuhDiriTerakhir['kategori'] }}
                                </x-badge>
                            </div>
                        @endif
                        {{-- Penanda Skor EWS terakhir (Observasi Lanjutan) — tampil bila sudah ada entri berskor --}}
                        @if (!empty($ewsTerakhir))
                            <div class="flex justify-end">
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-medium {{ EwsSkor::warnaKelas($ewsTerakhir['warna']) }}"
                                    title="Observasi {{ $ewsTerakhir['waktu'] }}{{ $ewsTerakhir['frekuensi'] ? ' — ' . $ewsTerakhir['frekuensi'] : '' }}{{ $ewsTerakhir['pantauUlang'] ? ', pantau ulang ' . $ewsTerakhir['pantauUlang'] : '' }}{{ $ewsTerakhir['lengkap'] ? '' : ' (parameter belum lengkap)' }}">
                                    <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M3 10a1 1 0 011-1h2.382l1.447-2.894a1 1 0 011.79.026L11.6 10.6l1.2-1.8A1 1 0 0113.618 8H16a1 1 0 110 2h-1.882l-1.947 2.92a1 1 0 01-1.79-.026L8.4 8.4 7.2 10.2A1 1 0 016.382 11H4a1 1 0 01-1-1z" clip-rule="evenodd" />
                                    </svg>
                                    EWS {{ $ewsTerakhir['total'] }}{{ $ewsTerakhir['kategori'] ? ' · ' . $ewsTerakhir['kategori'] : '' }}{{ $ewsTerakhir['varian'] !== 'DEWASA' ? ' · ' . $ewsTerakhir['varian'] : '' }}
                                    @if ($ewsTerakhir['pantauUlang'])
                                        <span class="font-normal opacity-80">· ulang {{ $ewsTerakhir['pantauUlang'] }}</span>
                                    @endif
                                    @if ($ewsTerakhir['terlambat'])
                                        <span class="font-semibold uppercase">terlambat</span>
                                    @endif
                                </span>
                            </div>
                        @endif


                        {{-- Leveling Dokter — sejajar di bawah badge status --}}
                        @if (!empty($levelingDokter))
                            <table class="text-xs w-full">
                                <thead>
                                    <tr class="text-muted-soft border-b border-hairline dark:border-gray-700">
                                        <th class="pb-0.5 pr-2 font-medium text-left">Dokter</th>
                                        <th class="pb-0.5 font-medium text-left">Leveling</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($levelingDokter as $dokterLeveling)
                                        @if (!empty($dokterLeveling['drName']))
                                            <tr wire:key="display-ri-ld-{{ $dokterLeveling['drId'] ?? $loop->index }}">
                                                <td class="py-0.5 pr-2 font-semibold text-brand">{{ $dokterLeveling['drName'] }}</td>
                                                <td class="py-0.5 text-muted">
                                                    {{ ($dokterLeveling['levelDokter'] ?? '') === 'RawatGabung' ? 'Rawat Gabung' : ($dokterLeveling['levelDokter'] ?? '-') }}
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        @endif
                    </div>

                </div>

            </div>
        </div>
    @else
        {{-- Empty state --}}
        <div class="flex flex-col items-center justify-center py-12 text-gray-300 dark:text-gray-600">
            <svg class="w-12 h-12 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                    d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
            </svg>
            <p class="text-sm font-medium">Data pasien Rawat Inap belum dimuat</p>
        </div>
    @endif
</div>

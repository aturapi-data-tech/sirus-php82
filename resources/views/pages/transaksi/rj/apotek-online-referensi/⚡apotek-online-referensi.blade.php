<?php

use Livewire\Component;
use Livewire\Attributes\Session;
use App\Http\Traits\BPJS\ApotekTrait;

/**
 * ╔══════════════════════════════════════════════════════════════════════════╗
 * ║  REFERENSI APOTEK ONLINE BPJS                                            ║
 * ╚══════════════════════════════════════════════════════════════════════════╝
 *
 * Layar penelusuran untuk endpoint Apotek Online yang sifatnya MEMBACA saja.
 * Satu halaman bertab, bukan enam halaman terpisah: keenamnya sama-sama
 * "ketik kata kunci, lihat balasan BPJS", dan memisahnya cuma menambah menu.
 *
 * Tiap tab memenuhi satu modul Checklist Pengujian Integrasi Sistem BPJS
 * (Web Service Apotek 2.0) yang menuntut tangkapan layar per butir:
 *
 *   Tab Setting Apotek   → modul 1  GET REFERENSI APOTEK
 *   Tab Faskes           → modul 2  GET REFERENSI PPK
 *   Tab Poli             → modul 4  GET REFERENSI POLI
 *   Tab Spesialis        → modul 6  GET REFERENSI SPESIALIS
 *   Tab Obat DPHO        → modul 3  GET REFERENSI OBAT (sisi referensi/obat)
 *   Tab Riwayat Peserta  → modul 15 DAFTAR PELAYANAN OBAT
 *
 * TAB DIKENDALIKAN DARI SERVER, bukan Alpine x-show. Isi tiap tab datang dari
 * panggilan HTTP dan berubah-ubah; island Alpine yang di-morph berulang sudah
 * pernah membuat layar lain hang di repo ini.
 *
 * TIDAK ADA PEMANGGILAN OTOMATIS SAAT HALAMAN DIBUKA. Setiap tarikan menembak
 * BPJS sungguhan dan terhitung kuota, jadi selalu menunggu petugas menekan
 * tombolnya sendiri.
 */
new class extends Component {
    use ApotekTrait;

    #[Session(key: 'apotek-online-referensi-tab')]
    public string $tab = 'setting';

    /** Kata kunci per tab — dipisah supaya berpindah tab tak menghapus isian sebelumnya. */
    public string $cariFaskes = '';
    public string $jenisFaskes = '2';
    public string $cariPoli = '';
    public string $kodeApotek = '';

    public string $jenisObat = '2';
    public string $tglResepObat = '';
    public string $filterObat = '';

    public string $noKartu = '';
    public string $riwayatAwal = '';
    public string $riwayatAkhir = '';

    /** Hasil tarikan terakhir tab aktif: ['ok' => bool, 'pesan' => string, 'rows' => array]. */
    public array $hasilTarikan = [];


    public function mount(): void
    {
        $this->kodeApotek = (string) config('bpjs.apotek.kdppk');
        $this->tglResepObat = now()->format('Y-m-d');
        $this->riwayatAwal = now()->startOfMonth()->format('Y-m-d');
        $this->riwayatAkhir = now()->format('Y-m-d');
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['setting', 'faskes', 'poli', 'spesialis', 'obat', 'riwayat'], true)) {
            $this->tab = $tab;
            $this->hasilTarikan = [];
        }
    }

    /* ═══════════ PENARIKAN ═══════════ */

    /**
     * Bungkus seragam untuk keenam tarikan: jalankan, terjemahkan balasan BPJS
     * jadi bentuk yang sama, dan pastikan kegagalan tetap terbaca petugas.
     *
     * Balasan Apotek Online tidak seragam bentuknya — ada yang mengembalikan
     * daftar langsung, ada yang membungkusnya dalam satu key. Perataannya
     * dikerjakan di satu tempat ini supaya tabel penampilnya cukup satu.
     */
    private function tarikDataBpjs(string $judul, callable $panggilEndpoint): void
    {
        $this->hasilTarikan = [];

        try {
            $balasan = $panggilEndpoint()->getData(true);
        } catch (\Throwable $e) {
            $this->hasilTarikan = ['ok' => false, 'pesan' => 'Gagal memanggil BPJS: ' . $e->getMessage(), 'rows' => []];
            return;
        }

        $kode = (string) ($balasan['metadata']['code'] ?? '');
        $pesan = (string) ($balasan['metadata']['message'] ?? 'tanpa keterangan');

        if ($kode !== '200') {
            $this->hasilTarikan = ['ok' => false, 'pesan' => $judul . ' ditolak — ' . $pesan, 'rows' => []];
            return;
        }

        $this->hasilTarikan = [
            'ok' => true,
            'pesan' => $judul . ' berhasil — ' . $pesan,
            'rows' => self::ratakan($balasan['response'] ?? []),
        ];
    }

    /**
     * Ratakan respons jadi daftar baris asosiatif.
     *
     * Tiga bentuk yang mungkin datang:
     *   [ {..}, {..} ]              daftar langsung
     *   { "list": [ {..}, {..} ] }  daftar terbungkus satu key
     *   { "a": 1, "b": 2 }          satu objek tunggal (mis. Setting Apotek)
     */
    private static function ratakan(mixed $response): array
    {
        if (!is_array($response) || $response === []) {
            return [];
        }

        if (array_is_list($response)) {
            return array_values(array_filter($response, 'is_array'));
        }

        foreach ($response as $isi) {
            if (is_array($isi) && array_is_list($isi) && $isi !== [] && is_array($isi[0])) {
                return $isi;
            }
        }

        // Daftar terbungkus DUA tingkat — Riwayat Obat: {"list": {"nokartu":…, "history": [ {..} ]}}.
        foreach ($response as $isi) {
            if (is_array($isi) && !array_is_list($isi)) {
                foreach ($isi as $isiDalam) {
                    if (is_array($isiDalam) && array_is_list($isiDalam) && $isiDalam !== [] && is_array($isiDalam[0])) {
                        return $isiDalam;
                    }
                }
            }
        }

        return [$response];
    }

    /* ── modul 1 ── */
    public function tarikSettingApotek(): void
    {
        $this->tarikDataBpjs('Setting Apotek', fn() => $this->apotek_referensi_setting($this->kodeApotek ?: null));
    }

    /* ── modul 2 ── */
    public function tarikReferensiFaskes(): void
    {
        if (trim($this->cariFaskes) === '') {
            $this->dispatch('toast', type: 'error', message: 'Isi nama faskes lebih dulu.');
            return;
        }
        $this->tarikDataBpjs('Referensi Faskes', fn() => $this->apotek_referensi_faskes($this->jenisFaskes, trim($this->cariFaskes)));
    }

    /* ── modul 4 ── */
    public function tarikReferensiPoli(): void
    {
        if (trim($this->cariPoli) === '') {
            $this->dispatch('toast', type: 'error', message: 'Isi nama poli lebih dulu.');
            return;
        }
        $this->tarikDataBpjs('Referensi Poli', fn() => $this->apotek_referensi_poli(trim($this->cariPoli)));
    }

    /* ── modul 6 ── */
    public function tarikReferensiSpesialis(): void
    {
        $this->tarikDataBpjs('Referensi Spesialis', fn() => $this->apotek_referensi_spesialistik());
    }

    /* ── modul 3 (sisi referensi/obat) ── */
    public function tarikReferensiObatDpho(): void
    {
        // BPJS menolak filter kosong: "Parameter nama tidak boleh kosong" (terbukti 2026-12-18).
        if (trim($this->filterObat) === '') {
            $this->dispatch('toast', type: 'error', message: 'Isi nama obat lebih dulu (mis. risperid).');
            return;
        }
        $this->tarikDataBpjs('Referensi Obat', fn() => $this->apotek_referensi_obat(
            $this->jenisObat,
            $this->tglResepObat,
            trim($this->filterObat)
        ));
    }

    /* ── modul 15 ── */
    public function tarikRiwayatObatPeserta(): void
    {
        if (trim($this->noKartu) === '') {
            $this->dispatch('toast', type: 'error', message: 'Isi nomor kartu peserta lebih dulu.');
            return;
        }
        $this->tarikDataBpjs('Riwayat Pelayanan Obat', fn() => $this->apotek_pelayanan_riwayat(
            $this->riwayatAwal,
            $this->riwayatAkhir,
            trim($this->noKartu)
        ));
    }

    /**
     * Susunan kolom per tab — field BPJS yang berkaitan DIGABUNG dalam satu sel (baris utama + baris kecil),
     * mis. nama obat di atas, kodenya di bawah. Tiap kolom: [judul, fn($row) → [utama, keterangan]].
     * Tab tanpa susunan / field tak dikenal → jatuh ke tampilan mentah nama field BPJS (lihat tabelHasil()).
     */
    private function susunanKolom(): array
    {
        $isiField = fn(array $row, string $namaField) => trim((string) (is_scalar($row[$namaField] ?? null) ? $row[$namaField] : ''));
        $rupiah = fn($nilai) => is_numeric($nilai) ? 'Rp' . number_format((float) $nilai, 0, ',', '.') : (string) $nilai;
        $angka = fn($nilai) => is_numeric($nilai) ? rtrim(rtrim(number_format((float) $nilai, 2, ',', '.'), '0'), ',') : (string) $nilai;
        $kodeNama = fn(string $judul) => [[$judul, fn($row) => [$isiField($row, 'nama'), $isiField($row, 'kode')]]];

        return match ($this->tab) {
            'setting' => [
                ['Apotek', fn($row) => [$isiField($row, 'kode'), trim($isiField($row, 'alamat') . ', ' . $isiField($row, 'kota'), ', ')]],
                ['Apoteker / Petugas', fn($row) => [$isiField($row, 'namaapoteker'), trim('Petugas: ' . $isiField($row, 'namapetugasapotek') . ' · NIP ' . $isiField($row, 'nippetugasapotek'))]],
                ['Kepala', fn($row) => [$isiField($row, 'namakepala'), $isiField($row, 'jabatankepala') . ' · NIP ' . $isiField($row, 'nipkepala')]],
                ['SIUP', fn($row) => [$isiField($row, 'siup'), '']],
                ['Verifikator BPJS', fn($row) => [$isiField($row, 'namaverifikator'), 'NPP ' . $isiField($row, 'nppverifikator')]],
                ['Cek Stok', fn($row) => [$isiField($row, 'checkstock') ?: '-', '']],
            ],
            'faskes' => $kodeNama('Faskes'),
            'poli' => $kodeNama('Poli'),
            'spesialis' => $kodeNama('Spesialis'),
            'obat' => [
                ['Obat DPHO', fn($row) => [$isiField($row, 'nama'), 'Kode ' . $isiField($row, 'kode')]],
                ['Harga', fn($row) => [$rupiah($isiField($row, 'harga')), '']],
            ],
            'riwayat' => [
                ['Tgl Pelayanan', fn($row) => [$isiField($row, 'tglpelayanan'), '']],
                ['Resep', fn($row) => ['No. ' . $isiField($row, 'noresep'), 'SJP ' . $isiField($row, 'nosjp')]],
                ['Obat', fn($row) => [$isiField($row, 'namaobat'), 'Kode ' . $isiField($row, 'kodeobat')]],
                ['Jumlah', fn($row) => [$angka($isiField($row, 'jmlobat')), '']],
            ],
            default => [],
        };
    }

    /** Tabel siap tampil: ['kolom' => [judul…], 'rows' => [[[utama, keterangan]…]…]]; mentah bila susunan tak cocok. */
    public function tabelHasil(): array
    {
        $rows = $this->hasilTarikan['rows'] ?? [];
        if ($rows === []) {
            return ['kolom' => [], 'rows' => []];
        }
        $susunan = $this->susunanKolom();
        $fieldPenanda = ['setting' => 'kode', 'faskes' => 'nama', 'poli' => 'nama', 'spesialis' => 'nama', 'obat' => 'nama', 'riwayat' => 'nosjp'][$this->tab] ?? null;
        if ($susunan === [] || $fieldPenanda === null || !array_key_exists($fieldPenanda, $rows[0])) {
            // Bentuk balasan berubah / tak dikenal → tampilkan apa adanya supaya tak ada data yang hilang.
            $namaFieldList = array_keys($rows[0]);
            return ['kolom' => $namaFieldList, 'rows' => array_map(fn($row) => array_map(
                fn($namaField) => [is_scalar($row[$namaField] ?? null) ? (string) $row[$namaField] : json_encode($row[$namaField] ?? null, JSON_UNESCAPED_UNICODE), ''],
                $namaFieldList), $rows)];
        }
        return [
            'kolom' => array_column($susunan, 0),
            'rows' => array_map(fn($row) => array_map(fn($kolomSusunan) => $kolomSusunan[1]($row), $susunan), $rows),
        ];
    }
};
?>

<div>
    <x-page-title title="Referensi Apotek Online"
        subtitle="Penelusuran data acuan BPJS — setting apotek, faskes, poli, spesialis, obat DPHO & riwayat obat peserta" />

    <div class="w-full h-[calc(100vh-5rem)] flex flex-col bg-surface-soft dark:bg-gray-800">
        <div class="flex flex-col flex-1 min-h-0 px-6 pt-0 pb-6">

            {{-- TOOLBAR — pola Pelayanan RJ (menempel di atas). Tab = satu modul checklist BPJS (dikendalikan
                 server); baris isian ikut tab, tombol tarik selalu di ujung kanan. --}}
            <div class="sticky z-30 px-4 pt-1 pb-2 border-b bg-surface-soft border-hairline top-16 dark:bg-gray-900 dark:border-gray-700">
                <x-tabs variant="underline">
                    <x-tab :active="$tab === 'setting'" wire:click="setTab('setting')">Setting Apotek</x-tab>
                    <x-tab :active="$tab === 'faskes'" wire:click="setTab('faskes')">Faskes</x-tab>
                    <x-tab :active="$tab === 'poli'" wire:click="setTab('poli')">Poli</x-tab>
                    <x-tab :active="$tab === 'spesialis'" wire:click="setTab('spesialis')">Spesialis</x-tab>
                    <x-tab :active="$tab === 'obat'" wire:click="setTab('obat')">Obat DPHO</x-tab>
                    <x-tab :active="$tab === 'riwayat'" wire:click="setTab('riwayat')">Riwayat Peserta</x-tab>
                </x-tabs>

                <div class="flex flex-wrap items-end gap-3 mt-2">

                        @if ($tab === 'setting')
                            <div class="w-full sm:w-64">
                                <x-input-label value="Kode Apotek (KDPPK)" />
                                <x-text-input wire:model="kodeApotek" class="w-full mt-1" placeholder="mis. 0184A012" />
                            </div>
                            <p class="flex-1 min-w-[16rem] text-xs text-muted dark:text-gray-400">
                                Balasannya memuat identitas apoteker &amp; verifikator, dan penanda
                                <strong>checkstock</strong> — bila bernilai aktif, BPJS ikut memvalidasi stok saat obat disimpan.
                            </p>
                            <x-primary-button type="button" class="shrink-0" wire:click="tarikSettingApotek"
                                wire:loading.attr="disabled" wire:target="tarikSettingApotek">
                                <span wire:loading.remove wire:target="tarikSettingApotek" class="inline-flex items-center gap-1.5"><x-ikon nama="muat-ulang" /> Tarik Setting</span>
                                <span wire:loading wire:target="tarikSettingApotek"><x-loading /> Menarik...</span>
                            </x-primary-button>
                        @endif

                        @if ($tab === 'faskes')
                            <div class="w-full sm:w-40">
                                <x-input-label value="Jenis Faskes" />
                                <x-select-input wire:model="jenisFaskes" class="w-full mt-1">
                                    <option value="1">1 — FKTP</option>
                                    <option value="2">2 — FKRTL</option>
                                </x-select-input>
                            </div>
                            <div class="w-full sm:w-72">
                                <x-input-label value="Nama Faskes" />
                                <x-text-input wire:model="cariFaskes" class="w-full mt-1" placeholder="mis. MADINAH"
                                    wire:keydown.enter="tarikReferensiFaskes" />
                            </div>
                            <x-primary-button type="button" class="ml-auto shrink-0" wire:click="tarikReferensiFaskes"
                                wire:loading.attr="disabled" wire:target="tarikReferensiFaskes">
                                <span wire:loading.remove wire:target="tarikReferensiFaskes" class="inline-flex items-center gap-1.5"><x-ikon nama="muat-ulang" /> Cari Faskes</span>
                                <span wire:loading wire:target="tarikReferensiFaskes"><x-loading /> Menarik...</span>
                            </x-primary-button>
                        @endif

                        @if ($tab === 'poli')
                            <div class="w-full sm:w-72">
                                <x-input-label value="Nama Poli" />
                                <x-text-input wire:model="cariPoli" class="w-full mt-1" placeholder="mis. JANTUNG"
                                    wire:keydown.enter="tarikReferensiPoli" />
                            </div>
                            <x-primary-button type="button" class="ml-auto shrink-0" wire:click="tarikReferensiPoli"
                                wire:loading.attr="disabled" wire:target="tarikReferensiPoli">
                                <span wire:loading.remove wire:target="tarikReferensiPoli" class="inline-flex items-center gap-1.5"><x-ikon nama="muat-ulang" /> Cari Poli</span>
                                <span wire:loading wire:target="tarikReferensiPoli"><x-loading /> Menarik...</span>
                            </x-primary-button>
                        @endif

                        @if ($tab === 'spesialis')
                            <p class="flex-1 min-w-[16rem] text-xs text-muted dark:text-gray-400">
                                Daftar spesialistik tidak memerlukan kata kunci — BPJS mengembalikan seluruhnya sekaligus.
                            </p>
                            <x-primary-button type="button" class="shrink-0" wire:click="tarikReferensiSpesialis"
                                wire:loading.attr="disabled" wire:target="tarikReferensiSpesialis">
                                <span wire:loading.remove wire:target="tarikReferensiSpesialis" class="inline-flex items-center gap-1.5"><x-ikon nama="muat-ulang" /> Tarik Daftar Spesialis</span>
                                <span wire:loading wire:target="tarikReferensiSpesialis"><x-loading /> Menarik...</span>
                            </x-primary-button>
                        @endif

                        @if ($tab === 'obat')
                            <div class="w-full sm:w-52">
                                <x-input-label value="Jenis Obat" />
                                <x-select-input wire:model="jenisObat" class="w-full mt-1">
                                    <option value="1">1 — Obat PRB</option>
                                    <option value="2">2 — Obat Kronis Belum Stabil</option>
                                    <option value="3">3 — Obat Kemoterapi</option>
                                </x-select-input>
                            </div>
                            <div class="w-full sm:w-44">
                                <x-input-label value="Tanggal Resep" />
                                <x-text-input type="date" wire:model="tglResepObat" class="w-full mt-1" />
                            </div>
                            <div class="w-full sm:w-56">
                                <x-input-label value="Nama Obat" :required="true" />
                                <x-text-input wire:model="filterObat" class="w-full mt-1" placeholder="mis. risperid"
                                    wire:keydown.enter="tarikReferensiObatDpho" />
                            </div>
                            <x-primary-button type="button" class="ml-auto shrink-0" wire:click="tarikReferensiObatDpho"
                                wire:loading.attr="disabled" wire:target="tarikReferensiObatDpho">
                                <span wire:loading.remove wire:target="tarikReferensiObatDpho" class="inline-flex items-center gap-1.5"><x-ikon nama="muat-ulang" /> Tarik Obat</span>
                                <span wire:loading wire:target="tarikReferensiObatDpho"><x-loading /> Menarik...</span>
                            </x-primary-button>
                        @endif

                        @if ($tab === 'riwayat')
                            <div class="w-full sm:w-60">
                                <x-input-label value="No. Kartu Peserta" />
                                <x-text-input wire:model="noKartu" class="w-full mt-1" placeholder="13 digit"
                                    wire:keydown.enter="tarikRiwayatObatPeserta" />
                            </div>
                            <div class="w-full sm:w-44">
                                <x-input-label value="Tanggal Awal" />
                                <x-text-input type="date" wire:model="riwayatAwal" class="w-full mt-1" />
                            </div>
                            <div class="w-full sm:w-44">
                                <x-input-label value="Tanggal Akhir" />
                                <x-text-input type="date" wire:model="riwayatAkhir" class="w-full mt-1" />
                            </div>
                            <x-primary-button type="button" class="ml-auto shrink-0" wire:click="tarikRiwayatObatPeserta"
                                wire:loading.attr="disabled" wire:target="tarikRiwayatObatPeserta">
                                <span wire:loading.remove wire:target="tarikRiwayatObatPeserta" class="inline-flex items-center gap-1.5"><x-ikon nama="muat-ulang" /> Tarik Riwayat</span>
                                <span wire:loading wire:target="tarikRiwayatObatPeserta"><x-loading /> Menarik...</span>
                            </x-primary-button>
                        @endif

                </div>

                {{-- KETERANGAN HASIL — sukses maupun ditolak ditampilkan apa adanya, karena pesan
                   | penolakan BPJS itulah yang perlu ikut ter-tangkapan-layar. --}}
                @if ($hasilTarikan)
                    <p class="flex items-center gap-1.5 mt-2 text-sm {{ $hasilTarikan['ok'] ? 'text-success' : 'text-error-deep dark:text-red-300' }}">
                        <x-ikon :nama="$hasilTarikan['ok'] ? 'setujui' : 'batal'" />
                        {{ $hasilTarikan['pesan'] }}
                        @if (($hasilTarikan['rows'] ?? []) !== [])
                            <x-badge variant="brand" class="ml-1">{{ count($hasilTarikan['rows']) }} baris</x-badge>
                        @endif
                    </p>
                @endif
            </div>

            {{-- TABEL HASIL — pola Pelayanan RJ: kartu tinggi penuh, judul kolom menempel, baris kartu.
                 Field BPJS yang berkaitan digabung per sel (tabelHasil()); bentuk tak dikenal tampil mentah. --}}
            @php $tabel = $this->tabelHasil(); @endphp
            <div class="flex flex-col flex-1 min-h-0 mt-4 border shadow-sm bg-canvas border-hairline rounded-2xl dark:border-gray-700 dark:bg-gray-900">
                <div class="flex-1 min-h-0 overflow-x-auto overflow-y-auto rounded-t-2xl">
                    <table class="w-full text-base -mt-3 border-separate border-spacing-y-3">
                        <thead class="sticky top-0 z-10 [&_th]:bg-surface-card dark:[&_th]:bg-gray-800">
                            <tr class="text-sm font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                                @forelse ($tabel['kolom'] as $judulKolom)
                                    <th class="px-6 py-3 whitespace-nowrap">{{ $judulKolom }}</th>
                                @empty
                                    <th class="px-6 py-3">Hasil</th>
                                @endforelse
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($tabel['rows'] as $indeksRow => $selList)
                                <tr wire:key="hasil-{{ $tab }}-{{ $indeksRow }}"
                                    class="transition shadow-sm rounded-2xl ring-1 ring-hairline bg-canvas hover:shadow-lg hover:bg-surface-soft dark:ring-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800">
                                    @foreach ($selList as [$utama, $keterangan])
                                        <td class="px-6 py-4 align-top">
                                            <div class="font-medium text-ink dark:text-gray-100">{{ $utama !== '' ? $utama : '-' }}</div>
                                            @if ($keterangan !== '')
                                                <div class="mt-0.5 text-sm text-muted dark:text-gray-400">{{ $keterangan }}</div>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ max(1, count($tabel['kolom'])) }}" class="px-6 py-16 text-center">
                                        <p class="text-base font-medium text-muted dark:text-gray-400">Belum ada hasil</p>
                                        <p class="mt-1 text-sm text-muted dark:text-gray-400">
                                            Tekan tombol tarik di atas. Tiap penarikan menembak BPJS sungguhan, jadi tidak dijalankan otomatis.
                                        </p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>

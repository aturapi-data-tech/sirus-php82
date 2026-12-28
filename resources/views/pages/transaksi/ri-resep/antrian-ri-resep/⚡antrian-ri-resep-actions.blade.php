<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithTtdTelaahPerwakilanTrait;
use App\Http\Traits\Stock\StockBalanceTrait;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithTtdTelaahPerwakilanTrait, StockBalanceTrait;

    /** Sumber obat resep RI = Apotek. */
    private const SL_CODE_APOTEK = '02';

    public ?int $slsNo = null;
    public ?int $riHdrNo = null;
    public ?int $eresepIndex = null;   // index ke eresepHdr (dokter — untuk display obat)
    public ?int $apotekIndex = null;   // index ke apotekHdr (apoteker — untuk telaah)
    public bool $isFormLocked = false;
    /**
     * IRISAN dokumen: cabang `apotekHdr` (model form telaah) + `eresepHdr` (dibaca untuk
     * ditampilkan) + nomor RM pasien.
     */
    public array $apotekHdr = [];
    public array $eresepHdr = [];
    public string $regNoPasien = '';

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan + regNo yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->apotekHdr = $data['apotekHdr'] ?? [];
        $this->eresepHdr = $data['eresepHdr'] ?? [];
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
    }

    /**
     * Tab modal: 'telaah' | 'resume'. Sengaja state server, bukan Alpine —
     * panel Resume memuat rekam-medis-display yang berat (~780 KB); dengan
     * x-show ia tetap ikut ter-render walau tabnya tak pernah dibuka.
     */
    public string $tabTelaah = 'telaah';

    public function setTabTelaah(string $tab): void
    {
        $this->tabTelaah = in_array($tab, ['telaah', 'resume'], true) ? $tab : 'telaah';
    }

    /**
     * Map productId → saldo apotek, dihitung sekali saat modal dibuka.
     * Tujuan: apoteker melihat ketersediaan per obat sebelum ttd telaah —
     * apoteker tidak bisa mengubah qty (qty dari dokter), jadi UI ini review-only.
     */
    public array $saldoPerObat = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['ri-resep-modal-telaah'];

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    /* ===============================
     | OPEN TELAAH
     =============================== */
    #[On('ri-resep-antrian.telaah.open')]
    public function open(int $slsNo): void
    {
        $this->resetForm();
        $this->tabTelaah = 'telaah';
        $this->slsNo = $slsNo;

        $sls = DB::table('imtxn_slshdrs')->where('sls_no', $slsNo)->first(['rihdr_no']);
        if (!$sls || !$sls->rihdr_no) {
            $this->dispatch('toast', type: 'error', message: 'Data resep tidak ditemukan.');
            return;
        }

        $this->riHdrNo = (int) $sls->rihdr_no;
        $this->muatDariDokumen($this->findDataRI($this->riHdrNo) ?: []);

        // Index ke eresepHdr (dokter) — untuk display obat di modal
        $this->eresepIndex = $this->findIndexInArr($this->eresepHdr ?? [], $slsNo);
        if ($this->eresepIndex === null) {
            $this->dispatch('toast', type: 'error', message: 'Header resep dokter tidak ditemukan untuk SLS ini.');
            return;
        }

        // Pastikan apotekHdr[apotekIndex] ada untuk slsNo (auto-create)
        $this->apotekHdr ??= [];
        $existing = $this->findIndexInArr($this->apotekHdr, $slsNo);
        if ($existing === null) {
            $this->apotekHdr[] = ['slsNo' => $slsNo];
            $existing = count($this->apotekHdr) - 1;
        }
        $this->apotekIndex = $existing;

        // Init defaults telaah resep & obat (di apotekHdr)
        $this->lengkapiDefaultTelaah($this->apotekIndex);

        // Hitung saldo apotek untuk semua obat unik di resep (non-racikan + racikan).
        $this->saldoPerObat = $this->hitungSaldoPerObat($this->eresepHdr[$this->eresepIndex] ?? []);

        $this->incrementVersion('ri-resep-modal-telaah');
        $this->dispatch('open-modal', name: 'ri-resep-telaah');
    }

    /**
     * Kumpulkan productId unik dari eresep + eresepRacikan, lalu query saldo apotek per productId.
     * Dipanggil sekali saat modal dibuka — hasil di-cache di {@see $saldoPerObat}.
     *
     * @param array $eresepHdr  Header eresep (single) — punya 'eresep' (non-racikan) dan 'eresepRacikan'.
     * @return array<string, float>  Map productId → saldo akhir.
     */
    private function hitungSaldoPerObat(array $eresepHdr): array
    {
        $ids = [];
        foreach ($eresepHdr['eresep'] ?? [] as $obat) {
            if (!empty($obat['productId'])) {
                $ids[(string) $obat['productId']] = true;
            }
        }
        foreach ($eresepHdr['eresepRacikan'] ?? [] as $rac) {
            if (!empty($rac['productId'])) {
                $ids[(string) $rac['productId']] = true;
            }
        }

        $saldo = [];
        foreach (array_keys($ids) as $pid) {
            $saldo[$pid] = $this->saldoStok(self::SL_CODE_APOTEK, $pid);
        }
        return $saldo;
    }

    /* ===============================
     | SAVE TELAAH RESEP
     =============================== */
    /* ===============================
     | BUKA KUNCI TELAAH (pola modul dokumen) — hanya pemegang Gate ri.dokumen.bukaKunci.
     | Cabut TTD SATU bagian di apotekHdr[$idx]; isian butir dipertahankan. Dicatat ke audit log.
     =============================== */
    public function bukaKunciTelaah(string $bagian): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if (!in_array($bagian, ['telaahResep', 'telaahObat'], true)) {
            return;
        }
        $label = $bagian === 'telaahResep' ? 'Telaah Resep' : 'Telaah Obat';

        try {
            DB::transaction(function () use ($bagian, $label) {
                $this->lockRIRow($this->riHdrNo);
                $fresh = $this->findDataRI($this->riHdrNo);
                $idx = $this->ensureApotekHdrIndex($fresh, $this->slsNo);
                if (empty($fresh['apotekHdr'][$idx][$bagian]['penanggungJawab'])) {
                    throw new \RuntimeException($label . ' belum ditandatangani.');
                }
                $pj = $fresh['apotekHdr'][$idx][$bagian]['penanggungJawab'];
                unset($fresh['apotekHdr'][$idx][$bagian]['penanggungJawab']);
                $this->updateJsonRI($this->riHdrNo, $fresh);
                $this->gantiStateDariDb($fresh, $idx, $bagian === 'telaahResep' ? 'telaahObat' : 'telaahResep');
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci ' . $label . ' apotek (resep ' . $this->slsNo . ') — TTD ' . ($pj['userLog'] ?? '-') . ' (' . ($pj['userLogDate'] ?? '-') . ') dicabut oleh ' . (auth()->user()->myuser_name ?? auth()->user()->name ?? '-'), 'MR');
            });
            $this->incrementVersion('ri-resep-modal-telaah');
            $this->dispatch('toast', type: 'success', message: 'Kunci ' . $label . ' dibuka — TTD dicabut, isian tetap. Koreksi lalu tandatangani ulang.');
            $this->afterSave();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    /** Satu tombol Simpan untuk kedua bagian (meniru Simpan EMR RJ) — setiap aksi memang menulis keduanya. */
    public function saveTelaah(): void
    {
        $this->saveTelaahResep();
    }

    public function saveTelaahResep(): void
    {
        if ($this->isFormLocked || $this->apotekIndex === null) {
            $this->dispatch('toast', type: 'error', message: 'Form tidak aktif.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                $idx = $this->ensureApotekHdrIndex($data, $this->slsNo);

                $data['apotekHdr'][$idx]['telaahResep'] =
                    array_replace($this->defaultTelaahResep(), $this->apotekHdr[$this->apotekIndex]['telaahResep'] ?? []);
                $data['apotekHdr'][$idx]['telaahObat'] =
                    array_replace($this->defaultTelaahObat(), $this->apotekHdr[$this->apotekIndex]['telaahObat'] ?? []);

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->gantiStateDariDb($data, $idx, 'telaahObat');
            });

            $this->incrementVersion('ri-resep-modal-telaah');
            $this->dispatch('toast', type: 'success', message: 'Telaah resep & obat tersimpan.');
            $this->afterSave();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD TELAAH RESEP
     =============================== */
    public function ttdTelaahResep(): void
    {
        if (!auth()->user()->hasRole('Apoteker')) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Apoteker yang dapat melakukan TTD-E Telaah Resep.');
            return;
        }

        $this->stempelTelaahResep($this->stempelPenggunaLogin(), null);
    }

    /** Tulis stempel TTD-E Telaah Resep: atas nama $penanggungJawab; $diwakilkanOleh terisi bila lewat perwakilan. */
    protected function stempelTelaahResep(array $penanggungJawab, ?array $diwakilkanOleh): void
    {

        $apotek = $this->apotekHdr[$this->apotekIndex] ?? null;
        if ($apotek && isset($apotek['telaahResep']['penanggungJawab'])) {
            $this->dispatch('toast', type: 'info', message: 'TTD-E Telaah Resep sudah dilakukan oleh ' . $apotek['telaahResep']['penanggungJawab']['userLog']);
            return;
        }

        try {
            DB::transaction(function () use ($penanggungJawab, $diwakilkanOleh) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                $idx = $this->ensureApotekHdrIndex($data, $this->slsNo);

                $data['apotekHdr'][$idx]['telaahResep'] =
                    array_replace($this->defaultTelaahResep(), $this->apotekHdr[$this->apotekIndex]['telaahResep'] ?? []);
                $data['apotekHdr'][$idx]['telaahObat'] =
                    array_replace($this->defaultTelaahObat(), $this->apotekHdr[$this->apotekIndex]['telaahObat'] ?? []);
                $data['apotekHdr'][$idx]['telaahResep']['penanggungJawab'] = $this->stempelDenganPerwakilan($penanggungJawab, $diwakilkanOleh);

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->gantiStateDariDb($data, $idx, 'telaahObat');
            });

            $this->incrementVersion('ri-resep-modal-telaah');
            $this->dispatch('toast', type: 'success', message: $this->pesanTtdBerhasil('Telaah Resep', $penanggungJawab, $diwakilkanOleh));
            $this->afterSave();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal TTD-E: ' . $e->getMessage());
        }
    }

    /* ===============================
     | SAVE TELAAH OBAT
     =============================== */
    public function saveTelaahObat(): void
    {
        if ($this->isFormLocked || $this->apotekIndex === null) {
            $this->dispatch('toast', type: 'error', message: 'Form tidak aktif.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                $idx = $this->ensureApotekHdrIndex($data, $this->slsNo);

                $data['apotekHdr'][$idx]['telaahResep'] =
                    array_replace($this->defaultTelaahResep(), $this->apotekHdr[$this->apotekIndex]['telaahResep'] ?? []);
                $data['apotekHdr'][$idx]['telaahObat'] =
                    array_replace($this->defaultTelaahObat(), $this->apotekHdr[$this->apotekIndex]['telaahObat'] ?? []);

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->gantiStateDariDb($data, $idx, 'telaahResep');
            });

            $this->incrementVersion('ri-resep-modal-telaah');
            $this->dispatch('toast', type: 'success', message: 'Telaah Obat berhasil disimpan.');
            $this->afterSave();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD TELAAH OBAT
     =============================== */
    public function ttdTelaahObat(): void
    {
        if (!auth()->user()->hasRole('Apoteker')) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Apoteker yang dapat melakukan TTD-E Telaah Obat.');
            return;
        }

        $this->stempelTelaahObat($this->stempelPenggunaLogin(), null);
    }

    /** Tulis stempel TTD-E Telaah Obat: atas nama $penanggungJawab; $diwakilkanOleh terisi bila lewat perwakilan. */
    protected function stempelTelaahObat(array $penanggungJawab, ?array $diwakilkanOleh): void
    {

        $apotek = $this->apotekHdr[$this->apotekIndex] ?? null;
        if ($apotek && isset($apotek['telaahObat']['penanggungJawab'])) {
            $this->dispatch('toast', type: 'info', message: 'TTD-E Telaah Obat sudah dilakukan oleh ' . $apotek['telaahObat']['penanggungJawab']['userLog']);
            return;
        }

        try {
            DB::transaction(function () use ($penanggungJawab, $diwakilkanOleh) {
                $this->lockRIRow($this->riHdrNo);
                $data = $this->findDataRI($this->riHdrNo);
                $idx = $this->ensureApotekHdrIndex($data, $this->slsNo);

                $data['apotekHdr'][$idx]['telaahResep'] =
                    array_replace($this->defaultTelaahResep(), $this->apotekHdr[$this->apotekIndex]['telaahResep'] ?? []);
                $data['apotekHdr'][$idx]['telaahObat'] =
                    array_replace($this->defaultTelaahObat(), $this->apotekHdr[$this->apotekIndex]['telaahObat'] ?? []);
                $data['apotekHdr'][$idx]['telaahObat']['penanggungJawab'] = $this->stempelDenganPerwakilan($penanggungJawab, $diwakilkanOleh);

                $this->updateJsonRI($this->riHdrNo, $data);
                $this->gantiStateDariDb($data, $idx, 'telaahResep');
            });

            $this->incrementVersion('ri-resep-modal-telaah');
            $this->dispatch('toast', type: 'success', message: $this->pesanTtdBerhasil('Telaah Obat', $penanggungJawab, $diwakilkanOleh));
            $this->afterSave();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal TTD-E: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CLOSE
     =============================== */
    /* TTD-E PERWAKILAN — logika di WithTtdTelaahPerwakilanTrait */
    protected function izinTtdPerwakilan(): string
    {
        return 'ri-resep.antrian.ttdTelaahPerwakilan';
    }

    protected function namaModalTtdPerwakilan(): string
    {
        return 'ttd-perwakilan-telaah-ri';
    }

    public function closeTelaah(): void
    {
        $this->dispatch('close-modal', name: 'ri-resep-telaah');
        $this->resetForm();
    }

    /* ===============================
     | DEFAULTS
     =============================== */
    private function defaultTelaahResep(): array
    {
        return [
            'kejelasanTulisanResep' => ['kejelasanTulisanResep' => 'Ya', 'desc' => ''],
            'tepatObat' => ['tepatObat' => 'Ya', 'desc' => ''],
            'tepatDosis' => ['tepatDosis' => 'Ya', 'desc' => ''],
            'tepatRute' => ['tepatRute' => 'Ya', 'desc' => ''],
            'tepatWaktu' => ['tepatWaktu' => 'Ya', 'desc' => ''],
            'duplikasi' => ['duplikasi' => 'Tidak', 'desc' => ''],
            'alergi' => ['alergi' => 'Tidak', 'desc' => ''],
            'interaksiObat' => ['interaksiObat' => 'Tidak', 'desc' => ''],
            'bbPasienAnak' => ['bbPasienAnak' => 'Ya', 'desc' => ''],
            'kontraIndikasiLain' => ['kontraIndikasiLain' => 'Tidak', 'desc' => ''],
        ];
    }

    private function defaultTelaahObat(): array
    {
        return [
            'obatdgnResep' => ['obatdgnResep' => 'Ya', 'desc' => ''],
            'jmlDosisdgnResep' => ['jmlDosisdgnResep' => 'Ya', 'desc' => ''],
            'rutedgnResep' => ['rutedgnResep' => 'Ya', 'desc' => ''],
            'waktuFrekPemberiandgnResep' => ['waktuFrekPemberiandgnResep' => 'Ya', 'desc' => ''],
        ];
    }

    /**
     * Pastikan telaahResep & telaahObat di state selalu punya SEMUA butir (nilai bawaan
     * untuk yang belum tersimpan). Dipanggil saat modal dibuka DAN setiap kali state
     * diganti isi DB sesudah simpan/TTD. Dulu penggantian itu membuang butir yang belum
     * pernah disimpan, sehingga TTD berikutnya menyimpan tanda tangan TANPA nilai —
     * di produksi 21/08–12/09/2026: 1.888 dari 3.100 telaah obat RJ ber-TTD kosong.
     * Simpan/TTD juga selalu menulis array_replace(default, state) supaya DB lengkap.
     */
    private function lengkapiDefaultTelaah(int $idx): void
    {
        foreach (['telaahResep' => $this->defaultTelaahResep(), 'telaahObat' => $this->defaultTelaahObat()] as $node => $default) {
            $this->apotekHdr[$idx][$node] = array_replace($default, $this->apotekHdr[$idx][$node] ?? []);
        }
    }

    /**
     * Ganti state dengan isi DB sesudah simpan/TTD SATU bagian, tanpa membuang isian bagian
     * lain (di apotekHdr[$idx]) yang baru diubah di layar tapi belum disimpan.
     */
    private function gantiStateDariDb(array $data, int $idx, string $nodeDipertahankan): void
    {
        $isianLayar = $this->apotekHdr[$this->apotekIndex][$nodeDipertahankan] ?? null;
        $this->muatDariDokumen($data);
        $this->apotekIndex = $idx;
        if (is_array($isianLayar)) {
            $this->apotekHdr[$idx][$nodeDipertahankan] = $isianLayar;
        }
        $this->lengkapiDefaultTelaah($idx);
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function findIndexInArr(array $arr, int $slsNo): ?int
    {
        foreach ($arr as $idx => $hdr) {
            if ((int) ($hdr['slsNo'] ?? 0) === $slsNo) {
                return $idx;
            }
        }
        return null;
    }

    private function ensureApotekHdrIndex(array &$data, int $slsNo): int
    {
        $data['apotekHdr'] ??= [];
        foreach ($data['apotekHdr'] as $idx => $h) {
            if ((int) ($h['slsNo'] ?? 0) === $slsNo) {
                return $idx;
            }
        }
        $data['apotekHdr'][] = ['slsNo' => $slsNo];
        return count($data['apotekHdr']) - 1;
    }

    private function afterSave(): void
    {
        $this->dispatch('ri-resep-refresh-after-antrian.saved');
    }

    private function resetForm(): void
    {
        $this->resetVersion();
        $this->slsNo = null;
        $this->riHdrNo = null;
        $this->eresepIndex = null;
        $this->apotekIndex = null;
        $this->isFormLocked = false;
        $this->apotekHdr = [];
        $this->eresepHdr = [];
        $this->regNoPasien = '';
        $this->saldoPerObat = [];
    }
};
?>

<div>
    <x-modal name="ri-resep-telaah" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full" wire:key="{{ $this->renderKey('ri-resep-modal-telaah', [$slsNo ?? 'new']) }}">

            @php
                $eresep = $eresepIndex !== null ? ($eresepHdr[$eresepIndex] ?? null) : null;
                $apotek = $apotekIndex !== null ? ($apotekHdr[$apotekIndex] ?? null) : null;
            @endphp

            {{-- HEADER — mengikuti EMR RJ: judul & nomor kunjungan dibuang, identitas
                 pasien yang jadi kepala modal supaya ruang layar terpakai penuh.
                 Nomor resep tetap dipertahankan sebagai badge: satu pasien RI bisa
                 punya beberapa resep, dan kartu identitas tidak memuatnya. --}}
            <div class="flex items-start justify-between gap-4 px-6 py-4 border-b border-hairline dark:border-gray-700">
                <div class="flex-1 min-w-0">
                    <livewire:pages::transaksi.ri-resep.display-pasien-ri-resep.display-pasien-ri-resep :slsNo="$slsNo"
                        wire:key="ri-resep-telaah-display-pasien-{{ $slsNo ?? 'new' }}" />
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    @if (!empty($eresep['resepNo']))
                        <x-badge variant="info">Resep #{{ $eresep['resepNo'] }}</x-badge>
                    @endif
                    <x-icon-button color="gray" type="button" wire:click="closeTelaah">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </x-icon-button>
                </div>
            </div>

            {{-- TAB --}}
            <div class="px-6 pt-4">
                <x-tabs variant="underline">
                    <x-tab :active="$tabTelaah === 'telaah'" wire:click="setTabTelaah('telaah')">Telaah</x-tab>
                    <x-tab :active="$tabTelaah === 'resume'" wire:click="setTabTelaah('resume')">Resume Rekam Medis</x-tab>
                </x-tabs>
            </div>

            @if ($tabTelaah === 'resume')
                {{-- REKAM MEDIS — riwayat kunjungan pasien. rjNoRefCopyTo sengaja TIDAK
                     dikirim: apoteker menelaah, bukan menulis resep, jadi tombol salin
                     resep ke kunjungan aktif tidak boleh aktif di sini. --}}
                @if (filled($regNoPasien))
                    <div class="px-6 py-4">
                        <livewire:pages::components.rekam-medis.rekam-medis-display.rekam-medis-display
                            :regNo="$regNoPasien"
                            wire:key="ri-resep-telaah-rekam-medis-{{ $regNoPasien }}-{{ $slsNo ?? 'none' }}" />
                    </div>
                @else
                    <div class="px-6 py-12 text-center text-muted-soft">Data pasien belum dimuat.</div>
                @endif
            @elseif (!$eresep || !$apotek)
                <div class="px-6 py-12 text-center text-muted-soft">Memuat data...</div>
            @else
                {{-- GRID --}}
                <div class="grid grid-cols-1 lg:grid-cols-3 divide-y lg:divide-y-0 lg:divide-x divide-hairline dark:divide-gray-700">

                    {{-- ══════════════ KIRI: TELAAH RESEP (2/3) ══════════════ --}}
                    <div class="flex flex-col lg:col-span-2">

                        <div class="flex-1 px-6 py-4">
                            {{-- Daftar obat (dari eresepHdr — dokter) --}}
                            @if (!empty($eresep['eresep']) || !empty($eresep['eresepRacikan']))
                                <div class="mb-4 p-3 bg-blue-50 rounded-xl border border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                                    <p class="text-xs font-semibold text-blue-700 dark:text-blue-300 mb-1.5">
                                        Daftar Obat dalam Resep (Dokter)
                                    </p>
                                    <div class="space-y-1">
                                        @foreach ($eresep['eresep'] ?? [] as $obat)
                                            @php
                                                $pid = (string) ($obat['productId'] ?? '');
                                                $qtyObat = (float) ($obat['qty'] ?? 0);
                                                $saldoObat = $pid !== '' ? ($saldoPerObat[$pid] ?? null) : null;
                                                $stokKurang = $saldoObat !== null && $qtyObat > $saldoObat;
                                                $saldoDisplay = $saldoObat !== null
                                                    ? rtrim(rtrim(number_format((float) $saldoObat, 2, ',', '.'), '0'), ',')
                                                    : null;
                                            @endphp
                                            <div class="flex justify-between text-xs text-blue-800 dark:text-blue-200">
                                                <span class="font-medium uppercase">
                                                    {{ $obat['productName'] ?? '-' }}
                                                    @if ($saldoDisplay !== null)
                                                        @if ($stokKurang)
                                                            <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300"
                                                                title="Stok Apotek kurang dari qty diminta">
                                                                Stok: {{ $saldoDisplay }} (kurang)
                                                            </span>
                                                        @else
                                                            <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"
                                                                title="Saldo Apotek">
                                                                Stok: {{ $saldoDisplay }}
                                                            </span>
                                                        @endif
                                                    @endif
                                                </span>
                                                <span class="text-blue-600 dark:text-blue-400 shrink-0">
                                                    No.{{ $obat['qty'] ?? '-' }} &mdash;
                                                    S{{ $obat['signaX'] ?? '-' }}dd{{ $obat['signaHari'] ?? '-' }}
                                                    @if (!empty($obat['catatanKhusus']))
                                                        ({{ $obat['catatanKhusus'] }})
                                                    @endif
                                                </span>
                                            </div>
                                        @endforeach
                                        @if (!empty($eresep['eresepRacikan']))
                                            @php $prevNo = null; @endphp
                                            @foreach ($eresep['eresepRacikan'] as $racikan)
                                                @isset($racikan['jenisKeterangan'])
                                                    @php
                                                        $pidR = (string) ($racikan['productId'] ?? '');
                                                        $qtyR = (float) ($racikan['qty'] ?? 0);
                                                        $saldoR = $pidR !== '' ? ($saldoPerObat[$pidR] ?? null) : null;
                                                        $kurangR = $saldoR !== null && $qtyR > $saldoR;
                                                        $saldoRDisplay = $saldoR !== null
                                                            ? rtrim(rtrim(number_format((float) $saldoR, 2, ',', '.'), '0'), ',')
                                                            : null;
                                                    @endphp
                                                    <div class="flex justify-between text-xs text-amber-800 dark:text-amber-200
                                                        {{ $prevNo !== ($racikan['noRacikan'] ?? null) ? 'mt-1 pt-1 border-t border-amber-200 dark:border-amber-700' : '' }}">
                                                        <span class="font-medium uppercase">
                                                            {{ $racikan['noRacikan'] ?? '-' }}/
                                                            {{ $racikan['productName'] ?? '-' }}
                                                            @if (!empty($racikan['dosis']))
                                                                &mdash; {{ $racikan['dosis'] }}
                                                            @endif
                                                            @if ($saldoRDisplay !== null)
                                                                @if ($kurangR)
                                                                    <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300"
                                                                        title="Stok Apotek kurang dari qty diminta">
                                                                        Stok: {{ $saldoRDisplay }} (kurang)
                                                                    </span>
                                                                @else
                                                                    <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"
                                                                        title="Saldo Apotek">
                                                                        Stok: {{ $saldoRDisplay }}
                                                                    </span>
                                                                @endif
                                                            @endif
                                                        </span>
                                                        @if (!empty($racikan['qty']) || !empty($racikan['catatan']) || !empty($racikan['catatanKhusus']))
                                                            <span class="text-amber-600 dark:text-amber-400 shrink-0">
                                                                @if (!empty($racikan['qty']))
                                                                    Jml Racikan {{ $racikan['qty'] }}{{ !empty($racikan['takar']) ? ' ' . $racikan['takar'] : '' }}
                                                                @endif
                                                                @if (!empty($racikan['catatan']))
                                                                    ({{ $racikan['catatan'] }})
                                                                @endif
                                                                {{ \App\Support\Options\RacikanOptions::teksSigna($racikan['catatanKhusus'] ?? '') }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                    @php $prevNo = $racikan['noRacikan'] ?? null; @endphp
                                                @endisset
                                            @endforeach
                                        @endif
                                    </div>
                                </div>
                            @endif

                            {{-- Form telaah resep (data di apotekHdr) --}}
                            @php
                                $telaahResepLabels = [
                                    'kejelasanTulisanResep' => 'Kejelasan Tulisan Resep',
                                    'tepatObat' => 'Tepat Obat',
                                    'tepatDosis' => 'Tepat Dosis',
                                    'tepatRute' => 'Tepat Rute',
                                    'tepatWaktu' => 'Tepat Waktu',
                                    'duplikasi' => 'Duplikasi Obat',
                                    'alergi' => 'Riwayat Alergi',
                                    'interaksiObat' => 'Interaksi Obat',
                                    'bbPasienAnak' => 'BB Pasien Anak',
                                    'kontraIndikasiLain' => 'Kontra Indikasi Lain',
                                ];
                            @endphp

                            @if (isset($apotek['telaahResep']))
                                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-3">
                                    @foreach ($apotek['telaahResep'] as $key => $field)
                                        @if ($key === 'penanggungJawab')
                                            @continue
                                        @endif
                                        @if (!is_array($field) || !isset($field[$key]))
                                            @continue
                                        @endif
                                        <div class="p-3 bg-surface-soft rounded-xl dark:bg-gray-800/50 border border-hairline-soft dark:border-gray-700">
                                            <div class="flex items-center gap-3">
                                                <div class="flex-1 min-w-0">
                                                    <p class="text-sm font-medium text-ink dark:text-white">
                                                        {{ $telaahResepLabels[$key] ?? $key }}
                                                    </p>
                                                </div>
                                                <div class="shrink-0">
                                                    <x-toggle
                                                        wire:model.live="apotekHdr.{{ $apotekIndex }}.telaahResep.{{ $key }}.{{ $key }}"
                                                        trueValue="Ya" falseValue="Tidak"
                                                        :disabled="isset($apotek['telaahResep']['penanggungJawab'])">
                                                        {{ ($field[$key] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak' }}
                                                    </x-toggle>
                                                </div>
                                            </div>
                                            <div class="mt-2">
                                                <x-text-input
                                                    wire:model="apotekHdr.{{ $apotekIndex }}.telaahResep.{{ $key }}.desc"
                                                    class="w-full text-xs py-1.5"
                                                    placeholder="Catatan (opsional)..."
                                                    :disabled="isset($apotek['telaahResep']['penanggungJawab'])" />
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                @if (isset($apotek['telaahResep']['penanggungJawab']))
                                    <div class="mt-4 p-3 bg-emerald-50 rounded-xl border border-emerald-100 dark:bg-emerald-900/10 dark:border-emerald-800">
                                        <p class="text-xs font-semibold text-emerald-700 dark:text-emerald-300 mb-2">
                                            Ringkasan Telaah Resep
                                        </p>
                                        <div class="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-1.5">
                                            @foreach ($apotek['telaahResep'] as $key => $field)
                                                @if ($key === 'penanggungJawab')
                                                    @continue
                                                @endif
                                                @if (!is_array($field) || !isset($field[$key]))
                                                    @continue
                                                @endif
                                                <div class="flex items-center gap-1.5 text-xs">
                                                    @if (($field[$key] ?? '') === 'Ya')
                                                        <span class="text-emerald-500">✓</span>
                                                        <span class="text-emerald-700 dark:text-emerald-300">{{ $telaahResepLabels[$key] ?? $key }}</span>
                                                    @else
                                                        <span class="text-error">✗</span>
                                                        <span class="text-error dark:text-rose-400">{{ $telaahResepLabels[$key] ?? $key }}</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif
                            @endif
                        </div>

                    </div>

                    {{-- ══════════════ KANAN: TELAAH OBAT ══════════════ --}}
                    <div class="flex flex-col">

                        <div class="flex-1 px-6 py-4">
                            @if (!empty($eresep['eresep']) || !empty($eresep['eresepRacikan']))
                                <div class="mb-4 p-3 bg-blue-50 rounded-xl border border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                                    <p class="text-xs font-semibold text-blue-700 dark:text-blue-300 mb-1.5">
                                        Daftar Obat dalam Resep (Dokter)
                                    </p>
                                    <div class="space-y-1">
                                        @foreach ($eresep['eresep'] ?? [] as $idx => $obat)
                                            @php
                                                $pidTo = (string) ($obat['productId'] ?? '');
                                                $qtyTo = (float) ($obat['qty'] ?? 0);
                                                $saldoTo = $pidTo !== '' ? ($saldoPerObat[$pidTo] ?? null) : null;
                                                $kurangTo = $saldoTo !== null && $qtyTo > $saldoTo;
                                                $saldoToDisplay = $saldoTo !== null
                                                    ? rtrim(rtrim(number_format((float) $saldoTo, 2, ',', '.'), '0'), ',')
                                                    : null;
                                            @endphp
                                            <div class="flex justify-between text-xs text-blue-800 dark:text-blue-200">
                                                <span>
                                                    <span class="inline-flex items-center justify-center w-4 h-4 rounded-full bg-blue-200 text-blue-800 dark:bg-blue-800 dark:text-blue-200 text-[9px] font-bold mr-1">{{ $idx + 1 }}</span>
                                                    <span class="font-medium uppercase">{{ $obat['productName'] ?? '-' }}</span>
                                                    @if ($saldoToDisplay !== null)
                                                        @if ($kurangTo)
                                                            <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300"
                                                                title="Stok Apotek kurang dari qty diminta">
                                                                Stok: {{ $saldoToDisplay }} (kurang)
                                                            </span>
                                                        @else
                                                            <span class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300"
                                                                title="Saldo Apotek">
                                                                Stok: {{ $saldoToDisplay }}
                                                            </span>
                                                        @endif
                                                    @endif
                                                </span>
                                                <span class="text-blue-600 dark:text-blue-400 shrink-0">
                                                    No.{{ $obat['qty'] ?? '-' }} &mdash;
                                                    S{{ $obat['signaX'] ?? '-' }}dd{{ $obat['signaHari'] ?? '-' }}
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @php
                                $telaahObatLabels = [
                                    'obatdgnResep' => 'Obat Sesuai Resep',
                                    'jmlDosisdgnResep' => 'Jumlah & Dosis Sesuai Resep',
                                    'rutedgnResep' => 'Rute Sesuai Resep',
                                    'waktuFrekPemberiandgnResep' => 'Waktu & Frekuensi Pemberian',
                                ];
                            @endphp

                            @if (isset($apotek['telaahObat']))
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    @foreach ($apotek['telaahObat'] as $key => $field)
                                        @if ($key === 'penanggungJawab')
                                            @continue
                                        @endif
                                        @if (!is_array($field) || !isset($field[$key]))
                                            @continue
                                        @endif
                                        <div class="p-3 bg-surface-soft rounded-xl dark:bg-gray-800/50 border border-hairline-soft dark:border-gray-700">
                                            <div class="flex items-center gap-3">
                                                <div class="flex-1 min-w-0">
                                                    <p class="text-sm font-medium text-ink dark:text-white">
                                                        {{ $telaahObatLabels[$key] ?? $key }}
                                                    </p>
                                                </div>
                                                <div class="shrink-0">
                                                    <x-toggle
                                                        wire:model.live="apotekHdr.{{ $apotekIndex }}.telaahObat.{{ $key }}.{{ $key }}"
                                                        trueValue="Ya" falseValue="Tidak"
                                                        :disabled="isset($apotek['telaahObat']['penanggungJawab'])">
                                                        {{ ($field[$key] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak' }}
                                                    </x-toggle>
                                                </div>
                                            </div>
                                            <div class="mt-2">
                                                <x-text-input
                                                    wire:model="apotekHdr.{{ $apotekIndex }}.telaahObat.{{ $key }}.desc"
                                                    class="w-full text-xs py-1.5"
                                                    placeholder="Catatan (opsional)..."
                                                    :disabled="isset($apotek['telaahObat']['penanggungJawab'])" />
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                @if (isset($apotek['telaahObat']['penanggungJawab']))
                                    <div class="mt-4 p-3 bg-blue-50 rounded-xl border border-blue-100 dark:bg-blue-900/10 dark:border-blue-800">
                                        <p class="text-xs font-semibold text-blue-700 dark:text-blue-300 mb-2">
                                            Ringkasan Telaah Obat
                                        </p>
                                        <div class="grid grid-cols-2 gap-1.5">
                                            @foreach ($apotek['telaahObat'] as $key => $field)
                                                @if ($key === 'penanggungJawab')
                                                    @continue
                                                @endif
                                                @if (!is_array($field) || !isset($field[$key]))
                                                    @continue
                                                @endif
                                                <div class="flex items-center gap-1.5 text-xs">
                                                    @if (($field[$key] ?? '') === 'Ya')
                                                        <span class="text-emerald-500">✓</span>
                                                        <span class="text-emerald-700 dark:text-emerald-300">{{ $telaahObatLabels[$key] ?? $key }}</span>
                                                    @else
                                                        <span class="text-error">✗</span>
                                                        <span class="text-error dark:text-rose-400">{{ $telaahObatLabels[$key] ?? $key }}</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif
                            @endif
                        </div>

                    </div>

                </div>
                {{-- FOOTER TUNGGAL — meniru EMR RJ (SOAP satu tampilan, satu Simpan): Simpan menulis telaah
                     resep & obat sekaligus; TTD-E tetap per bagian karena penanggung jawabnya dicatat terpisah. --}}
                @php
                    $ttdResep = $apotek['telaahResep']['penanggungJawab'] ?? null;
                    $ttdObat = $apotek['telaahObat']['penanggungJawab'] ?? null;
                @endphp
                <div
                    class="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 px-6 py-4 mt-auto border-t border-hairline bg-surface-soft rounded-b-xl dark:border-gray-700 dark:bg-gray-900">
                    <x-secondary-button wire:click="closeTelaah"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        @if ($ttdResep)
                            <span class="flex items-center gap-1.5 text-xs text-emerald-700 dark:text-emerald-300">
                                <svg class="w-4 h-4 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" /></svg>
                                <span>Resep: <strong>TTD-E</strong> {{ $ttdResep['userLog'] }} · {{ $ttdResep['userLogDate'] }}@if (!empty($ttdResep['diwakilkanOleh'])) <em>(diwakilkan {{ $ttdResep['diwakilkanOleh']['nama'] ?? '-' }})</em>@endif</span>
                            </span>
                            @can('ri.dokumen.bukaKunci')
                                <x-confirm-button variant="warning-soft" action="bukaKunciTelaah('telaahResep')"
                                    title="Buka Kunci Telaah Resep"
                                    message="TTD-E Telaah Resep akan dicabut dan bagian ini bisa diedit lagi. Isian butir tetap. Tindakan dicatat di audit log."
                                    confirmText="Ya, Buka Kunci" cancelText="Batal" class="text-xs gap-1">
                                    <x-ikon nama="buka-kunci" />
                                    Buka Kunci
                                </x-confirm-button>
                            @endcan
                        @endif
                        @if ($ttdObat)
                            <span class="flex items-center gap-1.5 text-xs text-blue-700 dark:text-blue-300">
                                <svg class="w-4 h-4 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" /></svg>
                                <span>Obat: <strong>TTD-E</strong> {{ $ttdObat['userLog'] }} · {{ $ttdObat['userLogDate'] }}@if (!empty($ttdObat['diwakilkanOleh'])) <em>(diwakilkan {{ $ttdObat['diwakilkanOleh']['nama'] ?? '-' }})</em>@endif</span>
                            </span>
                            @can('ri.dokumen.bukaKunci')
                                <x-confirm-button variant="warning-soft" action="bukaKunciTelaah('telaahObat')"
                                    title="Buka Kunci Telaah Obat"
                                    message="TTD-E Telaah Obat akan dicabut dan bagian ini bisa diedit lagi. Isian butir tetap. Tindakan dicatat di audit log."
                                    confirmText="Ya, Buka Kunci" cancelText="Batal" class="text-xs gap-1">
                                    <x-ikon nama="buka-kunci" />
                                    Buka Kunci
                                </x-confirm-button>
                            @endcan
                        @endif
                        @if (!$ttdResep || !$ttdObat)
                            <x-secondary-button wire:click="saveTelaah" wire:loading.attr="disabled">
                                <span wire:loading.remove wire:target="saveTelaah" class="flex items-center gap-1.5">
                                    <x-ikon nama="simpan" />
                                    Simpan Telaah
                                </span>
                                <span wire:loading wire:target="saveTelaah" class="flex items-center gap-1.5"><x-loading /> Menyimpan...</span>
                            </x-secondary-button>
                            @if (auth()->user()->hasRole('Apoteker'))
                                @if (!$ttdResep)
                                    <x-success-button wire:click="ttdTelaahResep" wire:loading.attr="disabled">
                                        <span wire:loading.remove wire:target="ttdTelaahResep" class="flex items-center gap-1.5">
                                            <x-ikon nama="ttd" />
                                            TTD-E Telaah Resep
                                        </span>
                                        <span wire:loading wire:target="ttdTelaahResep" class="flex items-center gap-1.5"><x-loading /> Proses TTD...</span>
                                    </x-success-button>
                                @endif
                                @if (!$ttdObat)
                                    <x-primary-button wire:click="ttdTelaahObat" wire:loading.attr="disabled">
                                        <span wire:loading.remove wire:target="ttdTelaahObat" class="flex items-center gap-1.5">
                                            <x-ikon nama="ttd" />
                                            TTD-E Telaah Obat &amp; Selesai
                                        </span>
                                        <span wire:loading wire:target="ttdTelaahObat" class="flex items-center gap-1.5"><x-loading /> Proses TTD...</span>
                                    </x-primary-button>
                                @endif
                            @elsecan('ri-resep.antrian.ttdTelaahPerwakilan')
                                <x-success-button wire:click="bukaTtdPerwakilan" wire:loading.attr="disabled">
                                    <span class="flex items-center gap-1.5">
                                        <x-ikon nama="ttd" />
                                        TTD-E atas nama Apoteker
                                    </span>
                                </x-success-button>
                            @else
                                <div class="px-3 py-2 text-xs text-amber-700 bg-amber-50 rounded-lg border border-amber-200 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-700">
                                    TTD-E hanya untuk Apoteker
                                </div>
                            @endif
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </x-modal>

    {{-- Per lembar resep: stempel ditulis ke apotekHdr[apotekIndex] (lembar yang sedang dibuka). --}}
    @can('ri-resep.antrian.ttdTelaahPerwakilan')
        <x-apotek.modal-ttd-perwakilan-telaah nama="ttd-perwakilan-telaah-ri" jalur="RI"
            :daftarApoteker="$this->daftarApotekerPerwakilan()"
            :sudahTtdResep="!empty($apotekHdr[$apotekIndex ?? -1]['telaahResep']['penanggungJawab'])"
            :sudahTtdObat="!empty($apotekHdr[$apotekIndex ?? -1]['telaahObat']['penanggungJawab'])" />
    @endcan
</div>

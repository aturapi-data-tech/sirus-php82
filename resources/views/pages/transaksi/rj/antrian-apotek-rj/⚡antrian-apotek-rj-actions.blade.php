<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Concerns\WithTtdTelaahPerwakilanTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

new class extends Component {
    use EmrRJTrait, WithRenderVersioningTrait, WithTtdTelaahPerwakilanTrait;

    public ?string $rjNo = null;
    public bool $isFormLocked = false;
    /**
     * IRISAN dokumen: dua cabang telaah (model form, wire:model) + dua cabang resep
     * (dibaca untuk ditampilkan) + satu skalar.
     *
     * Dokumen `datadaftarpolirj_json` utuh tidak disimpan di properti publik — ikut snapshot
     * Livewire tiap request. Setiap simpan/TTD tetap membaca ulang dokumen dari DB.
     */
    public array $telaahResep = [];
    public array $telaahObat = [];
    public array $eresep = [];
    public array $eresepRacikan = [];
    public string $regNoPasien = '';

    /** Penanda kunjungan sudah dimuat (guard tampilan; irisan bisa kosong secara sah). */
    public bool $dokumenTermuat = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-telaah-apotek'];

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

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    /* ===============================
     | OPEN TELAAH (shared modal)
     =============================== */
    #[On('antrian-apotek.telaah-resep.open')]
    public function openTelaahResep(string $rjNo): void
    {
        $this->openTelaahUnified($rjNo);
    }

    #[On('antrian-apotek.telaah-obat.open')]
    public function openTelaahObat(string $rjNo): void
    {
        $this->openTelaahUnified($rjNo);
    }

    private function openTelaahUnified(string $rjNo): void
    {
        $this->tabTelaah = 'telaah';
        $this->loadData($rjNo);

        // Init telaahResep defaults — merge agar key baru tidak hilang
        $this->lengkapiDefaultTelaah();

        $this->incrementVersion('modal-telaah-apotek');
        $this->dispatch('open-modal', name: 'telaah-apotek');
    }

    /* ===============================
     | SAVE TELAAH RESEP
     =============================== */
    /* ===============================
     | BUKA KUNCI TELAAH (pola modul dokumen) — hanya pemegang Gate rj.dokumen.bukaKunci.
     | Cabut TTD SATU bagian; isian butir dipertahankan supaya tinggal dikoreksi lalu
     | ditandatangani ulang. Dicatat ke audit log kunjungan.
     =============================== */
    public function bukaKunciTelaah(string $bagian): void
    {
        if (!auth()->user()?->can('rj.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if (!in_array($bagian, ['telaahResep', 'telaahObat'], true)) {
            return;
        }
        $label = $bagian === 'telaahResep' ? 'Telaah Resep' : 'Telaah Obat';

        try {
            DB::transaction(function () use ($bagian, $label) {
                $this->lockRJRow($this->rjNo);
                $fresh = $this->findDataRJ($this->rjNo) ?: [];
                if (empty($fresh[$bagian]['penanggungJawab'])) {
                    throw new \RuntimeException($label . ' belum ditandatangani.');
                }
                $pj = $fresh[$bagian]['penanggungJawab'];
                unset($fresh[$bagian]['penanggungJawab']);
                $this->updateJsonRJ($this->rjNo, $fresh);
                $this->gantiStateDariDb($fresh, $bagian === 'telaahResep' ? 'telaahObat' : 'telaahResep');
                $this->appendAdminLogRJ((int) $this->rjNo, 'Buka kunci ' . $label . ' apotek — TTD ' . ($pj['userLog'] ?? '-') . ' (' . ($pj['userLogDate'] ?? '-') . ') dicabut oleh ' . (auth()->user()->myuser_name ?? auth()->user()->name ?? '-'), 'MR');
            });
            $this->incrementVersion('modal-telaah-apotek');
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
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
                }

                $data['telaahResep'] = array_replace($this->defaultTelaahResep(), $this->telaahResep ?? []);
                $data['telaahObat'] = array_replace($this->defaultTelaahObat(), $this->telaahObat ?? []); // satu tampilan, satu simpan

                $this->updateJsonRJ($this->rjNo, $data);
                $this->gantiStateDariDb($data, 'telaahObat');
            });

            $this->incrementVersion('modal-telaah-apotek');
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

    /**
     * Tulis stempel TTD-E Telaah Resep. $penanggungJawab = apoteker penelaah (login sendiri ATAU
     * dipilih lewat perwakilan); $diwakilkanOleh terisi bila yang menekan tombol bukan apoteker itu.
     * Pemicu SATUSEHAT sama untuk keduanya — author QuestionnaireResponse = userLogCode apoteker.
     */
    protected function stempelTelaahResep(array $penanggungJawab, ?array $diwakilkanOleh): void
    {
        if (isset($this->telaahResep['penanggungJawab'])) {
            $this->dispatch('toast', type: 'info', message: 'TTD-E Telaah Resep sudah dilakukan oleh ' . $this->telaahResep['penanggungJawab']['userLog']);
            return;
        }

        try {
            DB::transaction(function () use ($penanggungJawab, $diwakilkanOleh) {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
                }

                $data['telaahResep'] = array_replace($this->defaultTelaahResep(), $this->telaahResep ?? []);
                $data['telaahObat'] = array_replace($this->defaultTelaahObat(), $this->telaahObat ?? []); // satu tampilan, satu simpan
                $data['telaahResep']['penanggungJawab'] = $this->stempelDenganPerwakilan($penanggungJawab, $diwakilkanOleh);

                $this->updateJsonRJ($this->rjNo, $data);
                $this->gantiStateDariDb($data, 'telaahObat');
            });

            $this->incrementVersion('modal-telaah-apotek');
            $this->dispatch('toast', type: 'success', message: $this->pesanTtdBerhasil('Telaah Resep', $penanggungJawab, $diwakilkanOleh));
            $this->afterSave();

            // SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): apoteker mengesahkan telaah → kirim Telaah Resep.
            if (!AntreanSatuSehat::jadwalkanPemicuRj((string) $this->rjNo, 'telaah-resep')) {
                $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
            }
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
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form dalam mode read-only.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
                }

                $data['telaahResep'] = array_replace($this->defaultTelaahResep(), $this->telaahResep ?? []); // satu tampilan, satu simpan
                $data['telaahObat'] = array_replace($this->defaultTelaahObat(), $this->telaahObat ?? []);

                $this->updateJsonRJ($this->rjNo, $data);
                $this->gantiStateDariDb($data, 'telaahResep');
            });

            $this->incrementVersion('modal-telaah-apotek');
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

    /** Tulis stempel TTD-E Telaah Obat (pola sama dengan stempelTelaahResep). */
    protected function stempelTelaahObat(array $penanggungJawab, ?array $diwakilkanOleh): void
    {
        if (isset($this->telaahObat['penanggungJawab'])) {
            $this->dispatch('toast', type: 'info', message: 'TTD-E Telaah Obat sudah dilakukan oleh ' . $this->telaahObat['penanggungJawab']['userLog']);
            return;
        }

        try {
            DB::transaction(function () use ($penanggungJawab, $diwakilkanOleh) {
                $this->lockRJRow($this->rjNo);

                $data = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($data)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan, simpan dibatalkan.');
                }

                $data['telaahResep'] = array_replace($this->defaultTelaahResep(), $this->telaahResep ?? []); // satu tampilan, satu simpan
                $data['telaahObat'] = array_replace($this->defaultTelaahObat(), $this->telaahObat ?? []);
                $data['telaahObat']['penanggungJawab'] = $this->stempelDenganPerwakilan($penanggungJawab, $diwakilkanOleh);

                $this->updateJsonRJ($this->rjNo, $data);
                $this->gantiStateDariDb($data, 'telaahResep');
            });

            $this->incrementVersion('modal-telaah-apotek');
            $this->dispatch('toast', type: 'success', message: $this->pesanTtdBerhasil('Telaah Obat', $penanggungJawab, $diwakilkanOleh));
            $this->afterSave();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal TTD-E: ' . $e->getMessage());
        }
    }

    /* TTD-E PERWAKILAN — logika di WithTtdTelaahPerwakilanTrait */
    protected function izinTtdPerwakilan(): string
    {
        return 'rj.antrian-apotek.ttdTelaahPerwakilan';
    }

    protected function namaModalTtdPerwakilan(): string
    {
        return 'ttd-perwakilan-telaah-rj';
    }

    /* ===============================
     | CLOSE MODAL
     =============================== */
    public function closeTelaah(): void
    {
        $this->dispatch('close-modal', name: 'telaah-apotek');
        $this->resetForm();
    }

    /* ===============================
     | DEFAULT STRUCTURES
     =============================== */
    /**
     * Butir telaah resep, dipetakan ke kuesioner baku SATUSEHAT Q0007
     * (https://fhir.kemkes.go.id/Questionnaire/Q0007) supaya bisa dikirim utuh
     * sebagai QuestionnaireResponse:
     *
     *   1.1 identitas pasien        <- bbPasienAnak (sebagian)
     *   1.2 identitas & paraf dokter<- identitasDokter
     *   1.3 tanggal resep           <- tanggalResep
     *   1.4 ruangan/unit asal       <- ruanganAsalResep
     *   2.1 nama/bentuk/kekuatan    <- tepatObat
     *   2.2 dosis & jumlah          <- tepatDosis
     *   2.3 stabilitas obat         <- stabilitasObat
     *   2.4 aturan & cara pakai     <- tepatRute + tepatWaktu
     *   3.1 ketepatan indikasi      <- ketepatanIndikasi
     *   3.2 duplikasi               <- duplikasi
     *   3.3 alergi                  <- alergi
     *   3.4 kontraindikasi          <- kontraIndikasiLain
     *   3.5 interaksi obat          <- interaksiObat
     *
     * kejelasanTulisanResep tidak punya padanan di Q0007 — dipertahankan karena
     * dipakai apoteker kita, hanya tidak ikut terkirim.
     *
     * Lima butir terakhir DITAMBAHKAN 21/08/2026 untuk menutup lubang Q0007.
     * Sengaja ditaruh di ekor: record lama mendapat key baru lewat `??=` yang juga
     * menempel di ekor, jadi urutan kartu tetap sama antara record lama dan baru.
     *
     * Nilai bawaan mengikuti sifat pertanyaan — "apakah sudah sesuai?" default 'Ya',
     * "apakah ada masalah?" (duplikasi/alergi/interaksi/kontraindikasi) default 'Tidak'.
     */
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
            'identitasDokter' => ['identitasDokter' => 'Ya', 'desc' => ''],
            'tanggalResep' => ['tanggalResep' => 'Ya', 'desc' => ''],
            'ruanganAsalResep' => ['ruanganAsalResep' => 'Ya', 'desc' => ''],
            'stabilitasObat' => ['stabilitasObat' => 'Ya', 'desc' => ''],
            'ketepatanIndikasi' => ['ketepatanIndikasi' => 'Ya', 'desc' => ''],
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
    /** Dokumen dibaca sebagai variabel LOKAL; hanya empat cabang + regNo yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->telaahResep = $data['telaahResep'] ?? [];
        $this->telaahObat = $data['telaahObat'] ?? [];
        $this->eresep = $data['eresep'] ?? [];
        $this->eresepRacikan = $data['eresepRacikan'] ?? [];
        $this->regNoPasien = (string) ($data['regNo'] ?? '');
        $this->dokumenTermuat = true;
    }

    private function lengkapiDefaultTelaah(): void
    {
        $this->telaahResep = array_replace($this->defaultTelaahResep(), $this->telaahResep);
        $this->telaahObat = array_replace($this->defaultTelaahObat(), $this->telaahObat);
    }

    /**
     * Ganti state dengan isi DB sesudah simpan/TTD SATU bagian, tanpa membuang isian bagian
     * lain yang baru diubah di layar (wire:model.live) tapi belum disimpan. Dulu isian itu
     * ikut lenyap lalu tertimpa nilai bawaan saat bagian lain di-TTD.
     */
    private function gantiStateDariDb(array $data, string $nodeDipertahankan): void
    {
        $isianLayar = $this->{$nodeDipertahankan};
        $this->muatDariDokumen($data);
        if (is_array($isianLayar)) {
            $this->{$nodeDipertahankan} = $isianLayar;
        }
        $this->lengkapiDefaultTelaah();
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function loadData(string $rjNo): void
    {
        $this->rjNo = $rjNo;
        $this->isFormLocked = false;

        $data = $this->findDataRJ($rjNo);

        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
    }

    private function afterSave(): void
    {
        $this->dispatch('refresh-after-apotek.saved');
    }

    private function resetForm(): void
    {
        $this->resetVersion();
        $this->rjNo = null;
        $this->isFormLocked = false;
        $this->telaahResep = [];
        $this->telaahObat = [];
        $this->eresep = [];
        $this->eresepRacikan = [];
        $this->regNoPasien = '';
        $this->dokumenTermuat = false;
    }
};
?>

<div>
    {{-- ============================================================
     | MODAL: TELAAH RESEP & OBAT (side-by-side grid)
     ============================================================ --}}
    <x-modal name="telaah-apotek" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full" wire:key="{{ $this->renderKey('modal-telaah-apotek', [$rjNo ?? 'new']) }}">

            {{-- HEADER — mengikuti EMR RJ: judul & nomor kunjungan dibuang, identitas
                 pasien yang jadi kepala modal supaya ruang layar terpakai penuh. --}}
            <div class="flex items-start justify-between gap-4 px-6 py-4 border-b border-hairline dark:border-gray-700">
                <div class="flex-1 min-w-0">
                    <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                        wire:key="telaah-apotek-display-pasien-{{ $rjNo ?? 'new' }}" />
                </div>
                <x-icon-button color="gray" type="button" wire:click="closeTelaah" class="shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </x-icon-button>
            </div>

            {{-- TAB --}}
            <div class="px-6 pt-4">
                <x-tabs variant="underline">
                    <x-tab :active="$tabTelaah === 'telaah'" wire:click="setTabTelaah('telaah')">Telaah</x-tab>
                    <x-tab :active="$tabTelaah === 'resume'" wire:click="setTabTelaah('resume')">Resume Rekam Medis</x-tab>
                </x-tabs>
            </div>

            @if ($tabTelaah === 'telaah')
            {{-- GRID: TELAAH RESEP (KIRI, 2 unit) | TELAAH OBAT (KANAN, 1 unit) --}}
            <div class="grid grid-cols-1 lg:grid-cols-3 divide-y lg:divide-y-0 lg:divide-x divide-hairline dark:divide-gray-700">

                {{-- ══════════════ KOLOM KIRI: TELAAH RESEP (2/3 width) ══════════════ --}}
                <div class="flex flex-col lg:col-span-2">

                {{-- BODY --}}
                <div class="flex-1 px-6 py-4">
                    @if ($dokumenTermuat)

                        {{-- Info obat --}}
                        @if (!empty($eresep) || !empty($eresepRacikan))
                            <div
                                class="mb-4 p-3 bg-blue-50 rounded-xl border border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                                <p class="text-xs font-semibold text-blue-700 dark:text-blue-300 mb-1.5">Daftar Obat
                                    dalam Resep</p>
                                <div class="space-y-1">
                                    @foreach ($eresep ?? [] as $obat)
                                        <div class="flex justify-between text-xs text-blue-800 dark:text-blue-200">
                                            <span
                                                class="font-medium uppercase">{{ $obat['productName'] ?? '-' }}</span>
                                            <span class="text-blue-600 dark:text-blue-400 shrink-0">
                                                No.{{ $obat['qty'] ?? '-' }} &mdash;
                                                S{{ $obat['signaX'] ?? '-' }}dd{{ $obat['signaHari'] ?? '-' }}
                                                @if (!empty($obat['catatanKhusus']))
                                                    ({{ $obat['catatanKhusus'] }})
                                                @endif
                                            </span>
                                        </div>
                                    @endforeach
                                    @if (!empty($eresepRacikan))
                                        @php $prevNo = null; @endphp
                                        @foreach ($eresepRacikan as $racikan)
                                            @isset($racikan['jenisKeterangan'])
                                                <div
                                                    class="flex justify-between text-xs text-amber-800 dark:text-amber-200
                                                {{ $prevNo !== ($racikan['noRacikan'] ?? null) ? 'mt-1 pt-1 border-t border-amber-200 dark:border-amber-700' : '' }}">
                                                    <span class="font-medium uppercase">
                                                        {{ $racikan['noRacikan'] ?? '-' }}/
                                                        {{ $racikan['productName'] ?? '-' }}
                                                        @if (!empty($racikan['dosis']))
                                                            &mdash; {{ $racikan['dosis'] }}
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

                        {{-- Form telaah resep --}}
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
                                'identitasDokter' => 'Identitas & Paraf Dokter',
                                'tanggalResep' => 'Tanggal Resep',
                                'ruanganAsalResep' => 'Ruangan/Unit Asal Resep',
                                'stabilitasObat' => 'Stabilitas Obat',
                                'ketepatanIndikasi' => 'Ketepatan Indikasi & Waktu Penggunaan',
                            ];
                        @endphp

                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-3">
                            @foreach ($telaahResep as $key => $field)
                                @if ($key === 'penanggungJawab')
                                    @continue
                                @endif
                                @if (!is_array($field) || !isset($field[$key]))
                                    @continue
                                @endif
                                <div
                                    class="p-3 bg-surface-soft rounded-xl dark:bg-gray-800/50 border border-hairline-soft dark:border-gray-700">
                                    <div class="flex items-center gap-3">
                                        <div class="flex-1 min-w-0">
                                            <p class="text-sm font-medium text-ink dark:text-white">
                                                {{ $telaahResepLabels[$key] ?? $key }}
                                            </p>
                                        </div>
                                        <div class="shrink-0">
                                            <x-toggle
                                                wire:model.live="telaahResep.{{ $key }}.{{ $key }}"
                                                trueValue="Ya" falseValue="Tidak" :disabled="isset($telaahResep['penanggungJawab'])">
                                                {{ ($field[$key] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak' }}
                                            </x-toggle>
                                        </div>
                                    </div>
                                    <div class="mt-2">
                                        <x-text-input wire:model="telaahResep.{{ $key }}.desc"
                                            class="w-full text-xs py-1.5" placeholder="Catatan (opsional)..."
                                            :disabled="isset($telaahResep['penanggungJawab'])" />
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        {{-- Ringkasan setelah TTD --}}
                        @if (isset($telaahResep['penanggungJawab']))
                            <div
                                class="mt-4 p-3 bg-emerald-50 rounded-xl border border-emerald-100 dark:bg-emerald-900/10 dark:border-emerald-800">
                                <p class="text-xs font-semibold text-emerald-700 dark:text-emerald-300 mb-2">Ringkasan
                                    Telaah Resep</p>
                                <div class="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-1.5">
                                    @foreach ($telaahResep as $key => $field)
                                        @if ($key === 'penanggungJawab')
                                            @continue
                                        @endif
                                        @if (!is_array($field) || !isset($field[$key]))
                                            @continue
                                        @endif
                                        <div class="flex items-center gap-1.5 text-xs">
                                            @if (($field[$key] ?? '') === 'Ya')
                                                <span class="text-emerald-500">✓</span>
                                                <span
                                                    class="text-emerald-700 dark:text-emerald-300">{{ $telaahResepLabels[$key] ?? $key }}</span>
                                            @else
                                                <span class="text-error">✗</span>
                                                <span
                                                    class="text-error dark:text-rose-400">{{ $telaahResepLabels[$key] ?? $key }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @else
                        <div class="py-8 text-center text-muted-soft">Memuat data telaah resep...</div>
                    @endif
                </div>

                </div>

                {{-- ══════════════ KOLOM KANAN: TELAAH OBAT ══════════════ --}}
                <div class="flex flex-col">

                {{-- BODY --}}
                <div class="flex-1 px-6 py-4">
                    @if (isset($telaahObat))

                        {{-- Daftar obat --}}
                        @if (!empty($eresep) || !empty($eresepRacikan))
                            <div
                                class="mb-4 p-3 bg-blue-50 rounded-xl border border-blue-200 dark:bg-blue-900/20 dark:border-blue-700">
                                <p class="text-xs font-semibold text-blue-700 dark:text-blue-300 mb-1.5">Daftar Obat
                                    dalam Resep</p>
                                <div class="space-y-1">
                                    @foreach ($eresep ?? [] as $idx => $obat)
                                        <div class="flex justify-between text-xs text-blue-800 dark:text-blue-200">
                                            <span>
                                                <span
                                                    class="inline-flex items-center justify-center w-4 h-4 rounded-full bg-blue-200 text-blue-800 dark:bg-blue-800 dark:text-blue-200 text-[9px] font-bold mr-1">{{ $idx + 1 }}</span>
                                                <span
                                                    class="font-medium uppercase">{{ $obat['productName'] ?? '-' }}</span>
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
                                    @if (!empty($eresepRacikan))
                                        @php $prevNo = null; @endphp
                                        @foreach ($eresepRacikan as $racikan)
                                            @isset($racikan['jenisKeterangan'])
                                                <div
                                                    class="flex justify-between text-xs text-amber-800 dark:text-amber-200
                                                {{ $prevNo !== ($racikan['noRacikan'] ?? null) ? 'mt-1 pt-1 border-t border-amber-200 dark:border-amber-700' : '' }}">
                                                    <span class="font-medium uppercase">
                                                        {{ $racikan['noRacikan'] ?? '-' }}/
                                                        {{ $racikan['productName'] ?? '-' }}
                                                        @if (!empty($racikan['dosis']))
                                                            &mdash; {{ $racikan['dosis'] }}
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

                        {{-- Form telaah obat --}}
                        @php
                            $telaahObatLabels = [
                                'obatdgnResep' => 'Obat Sesuai Resep',
                                'jmlDosisdgnResep' => 'Jumlah & Dosis Sesuai Resep',
                                'rutedgnResep' => 'Rute Sesuai Resep',
                                'waktuFrekPemberiandgnResep' => 'Waktu & Frekuensi Pemberian',
                            ];
                        @endphp

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            @foreach ($telaahObat as $key => $field)
                                @if ($key === 'penanggungJawab')
                                    @continue
                                @endif
                                @if (!is_array($field) || !isset($field[$key]))
                                    @continue
                                @endif
                                <div
                                    class="p-3 bg-surface-soft rounded-xl dark:bg-gray-800/50 border border-hairline-soft dark:border-gray-700">
                                    <div class="flex items-center gap-3">
                                        <div class="flex-1 min-w-0">
                                            <p class="text-sm font-medium text-ink dark:text-white">
                                                {{ $telaahObatLabels[$key] ?? $key }}
                                            </p>
                                        </div>
                                        <div class="shrink-0">
                                            <x-toggle
                                                wire:model.live="telaahObat.{{ $key }}.{{ $key }}"
                                                trueValue="Ya" falseValue="Tidak" :disabled="isset($telaahObat['penanggungJawab'])">
                                                {{ ($field[$key] ?? 'Tidak') === 'Ya' ? 'Ya' : 'Tidak' }}
                                            </x-toggle>
                                        </div>
                                    </div>
                                    <div class="mt-2">
                                        <x-text-input wire:model="telaahObat.{{ $key }}.desc"
                                            class="w-full text-xs py-1.5" placeholder="Catatan (opsional)..."
                                            :disabled="isset($telaahObat['penanggungJawab'])" />
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        {{-- Ringkasan setelah TTD --}}
                        @if (isset($telaahObat['penanggungJawab']))
                            <div
                                class="mt-4 p-3 bg-blue-50 rounded-xl border border-blue-100 dark:bg-blue-900/10 dark:border-blue-800">
                                <p class="text-xs font-semibold text-blue-700 dark:text-blue-300 mb-2">Ringkasan
                                    Telaah Obat</p>
                                <div class="grid grid-cols-2 gap-1.5">
                                    @foreach ($telaahObat as $key => $field)
                                        @if ($key === 'penanggungJawab')
                                            @continue
                                        @endif
                                        @if (!is_array($field) || !isset($field[$key]))
                                            @continue
                                        @endif
                                        <div class="flex items-center gap-1.5 text-xs">
                                            @if (($field[$key] ?? '') === 'Ya')
                                                <span class="text-emerald-500">✓</span>
                                                <span
                                                    class="text-emerald-700 dark:text-emerald-300">{{ $telaahObatLabels[$key] ?? $key }}</span>
                                            @else
                                                <span class="text-error">✗</span>
                                                <span
                                                    class="text-error dark:text-rose-400">{{ $telaahObatLabels[$key] ?? $key }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @else
                        <div class="py-8 text-center text-muted-soft">Memuat data telaah obat...</div>
                    @endif
                </div>

                </div> {{-- /KOLOM KANAN --}}

            </div> {{-- /GRID --}}
            {{-- FOOTER TUNGGAL — meniru EMR RJ (SOAP satu tampilan, satu Simpan): Simpan menulis telaah
                 resep & obat sekaligus; TTD-E tetap per bagian karena penanggung jawabnya dicatat terpisah. --}}
            @php
                $ttdResep = $telaahResep['penanggungJawab'] ?? null;
                $ttdObat = $telaahObat['penanggungJawab'] ?? null;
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
                        @can('rj.dokumen.bukaKunci')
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
                        @can('rj.dokumen.bukaKunci')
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
                        @elsecan('rj.antrian-apotek.ttdTelaahPerwakilan')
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

            @if ($tabTelaah === 'resume')
                {{-- REKAM MEDIS — riwayat kunjungan pasien. rjNoRefCopyTo sengaja TIDAK
                     dikirim: apoteker menelaah, bukan menulis resep, jadi tombol salin
                     resep ke kunjungan aktif tidak boleh aktif di sini. --}}
                @if (filled($regNoPasien))
                    <div class="px-6 py-4">
                        <livewire:pages::components.rekam-medis.rekam-medis-display.rekam-medis-display
                            :regNo="$regNoPasien"
                            wire:key="telaah-apotek-rekam-medis-{{ $regNoPasien }}-{{ $rjNo ?? 'none' }}" />
                    </div>
                @else
                    <div class="px-6 py-12 text-center text-muted-soft">Data pasien belum dimuat.</div>
                @endif
            @endif
        </div>
    </x-modal>

    @can('rj.antrian-apotek.ttdTelaahPerwakilan')
        <x-apotek.modal-ttd-perwakilan-telaah nama="ttd-perwakilan-telaah-rj" jalur="RJ"
            :daftarApoteker="$this->daftarApotekerPerwakilan()"
            :sudahTtdResep="!empty($telaahResep['penanggungJawab'])"
            :sudahTtdObat="!empty($telaahObat['penanggungJawab'])" />
    @endcan
</div>

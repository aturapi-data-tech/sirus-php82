<?php
// resources/views/pages/transaksi/ri/emr-ri/perencanaan/rm-perencanaan-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\BPJS\VclaimTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Livewire\Attributes\On;
use Illuminate\Support\Str;
use App\Support\Options\DischargePlanningOptions;
use App\Support\Terminologi\B02EncounterDischargeDisposition;
use App\Support\NomorSuratKematian;
use App\Http\Traits\Concerns\WithValidationToastTrait;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public bool $isBPJS = false;
    public ?string $riHdrNo = null;
    /**
     * IRISAN dokumen: cabang `perencanaan` (model form) + empat nilai dari cabang lain
     * (jenis klaim, nomor & tanggal SEP, penanda kasus polisi).
     */
    public array $perencanaan = [];
    public string $klaimId = '';
    public string $noSep = '';
    public ?string $tglSep = null;
    public bool $kasusPolisi = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan + skalar yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->perencanaan = $data['perencanaan'] ?? [];
        $this->klaimId = (string) ($data['klaimId'] ?? '');
        $this->noSep = (string) ($data['sep']['noSep'] ?? '');
        $this->tglSep = $data['sep']['reqSep']['request']['t_sep']['tglSep'] ?? null;
        $this->kasusPolisi = (bool) ($data['kPolisi'] ?? false);
    }

    // Form entri Discharge Planning (multi-entri). Ditambahkan ke array in-memory,
    // dipersist saat store() — sama pola dengan field perencanaan lain di form ini.
    public array $formPelayanan = [];
    public array $formAlat = [];

    // Opsi status pulang = SUMBER TUNGGAL di App\Support\Terminologi\B02EncounterDischargeDisposition::OPTIONS
    // (dipakai bareng cetak ringkasan pulang). Diisi saat mount().
    public array $tindakLanjutOptions = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-perencanaan-ri'];

    /**
     * riHdrNo datang lewat PROP dari induk (anak lahir di dalam @if($riHdrNo)), bukan lagi
     * lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk reloadEvent tab & pemanggil lain.
     */
    public function mount(?string $riHdrNo = null): void
    {
        $this->registerAreas(['modal-perencanaan-ri']);
        $this->tindakLanjutOptions = B02EncounterDischargeDisposition::OPTIONS;

        if (filled($riHdrNo)) {
            $this->open($riHdrNo);
        }
    }

    #[On('open-rm-perencanaan-ri')]
    public function open(string $riHdrNo): void
    {
        if (empty($riHdrNo)) {
            return;
        }

        $this->riHdrNo = $riHdrNo;
        $this->resetForm();
        $this->resetValidation();

        $data = $this->findDataRI($riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);
        $this->perencanaan ??= [
            'tindakLanjut' => [
                'tindakLanjut' => '',
                'tindakLanjutKode' => '',
                'statusPulang' => '',
                'noSuratMeninggal' => '',
                'tglMeninggal' => '',
                'tglPulang' => '',
                'noLPManual' => '',
                'noSep' => '',
            ],
            // Kondisi saat keluar (bab 26) & prognosis (bab 23) — label pilihan; kode SNOMED tetap
            // dari App\Support\Terminologi\C09ConditionKondisiPulang / Prognosis.
            'kondisiPulang' => ['kondisiPulang' => ''],
            'prognosis' => ['prognosis' => '', 'keteranganPrognosis' => ''],
            'dischargePlanning' => [
                'pelayananBerkelanjutan' => ['pelayananBerkelanjutan' => 'Tidak Ada', 'ketPelayananBerkelanjutan' => '', 'pelayananBerkelanjutanData' => []],
                'penggunaanAlatBantu' => ['penggunaanAlatBantu' => 'Tidak Ada', 'ketPenggunaanAlatBantu' => '', 'penggunaanAlatBantuData' => []],
            ],
        ];

        $klaimStatus =
            DB::table('rsmst_klaimtypes')
                ->where('klaim_id', $this->klaimId)
                ->value('klaim_status') ?? 'UMUM';

        $this->isBPJS = $klaimStatus === 'BPJS';

        if ($this->isBPJS && empty($this->perencanaan['tindakLanjut']['noSep'])) {
            $this->perencanaan['tindakLanjut']['noSep'] = $this->noSep;
        }

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo); // ← trait

        $this->incrementVersion('modal-perencanaan-ri');
    }

    /** Kartu-tombol Tindak Lanjut → set nilai lalu jalankan logika yang sama dengan hook wire:model di bawah. */
    public function pilihTindakLanjut(string $kode): void
    {
        if ($this->isFormLocked || collect($this->tindakLanjutOptions)->firstWhere('tindakLanjutKode', $kode) === null) {
            return;
        }
        $this->perencanaan['tindakLanjut']['tindakLanjut'] = $kode;
        $this->updatedPerencanaanTindakLanjutTindakLanjut($kode);
    }

    /** Hook Livewire untuk wire:model "perencanaan.tindakLanjut.tindakLanjut" — NAMA method wajib mengikuti jalur properti itu. */
    public function updatedPerencanaanTindakLanjutTindakLanjut(string $val): void
    {
        $opt = collect($this->tindakLanjutOptions)->firstWhere('tindakLanjutKode', $val);
        if ($opt) {
            $this->perencanaan['tindakLanjut']['tindakLanjutKode'] = $opt['tindakLanjutKode'];
            $this->perencanaan['tindakLanjut']['statusPulang'] = $opt['tindakLanjutKodeBpjs'];

            // Meninggal (statusPulang BPJS 4): No. Surat Meninggal WAJIB saat update pulang
            // SEP (VclaimTrait: required_if statusPulang=4|min:5), tapi kenyataannya sering
            // dibiarkan kosong. Isi otomatis dgn stempel waktu — pola yyyymmddhh24miss yang
            // sama dgn Surat Kematian UGD, tak butuh sequence/DDL & tak mungkin bentrok.
            //
            // JANGAN timpa yang sudah terisi: bisa nomor manual RS yang sudah terlanjur
            // dilaporkan/dicetak. Field tetap bisa diedit petugas — ini default, bukan kunci.
            if ((string) $opt['tindakLanjutKodeBpjs'] === '4' && trim((string) ($this->perencanaan['tindakLanjut']['noSuratMeninggal'] ?? '')) === '') {
                $this->perencanaan['tindakLanjut']['noSuratMeninggal'] = NomorSuratKematian::generate();
            }
        }
        $this->store();
    }

    /** @return array<string, string> */
    private function defaultFormPelayanan(): array
    {
        return ['jenisPelayanan' => '', 'ketJenis' => '', 'tempatFasyankes' => '', 'tglRencana' => ''];
    }

    /** @return array<string, string> */
    private function defaultFormAlat(): array
    {
        return ['jenisAlat' => '', 'ketAlat' => '', 'durasi' => '', 'sumberAlat' => ''];
    }

    protected function rules(): array
    {
        return [
            'formPelayanan.jenisPelayanan' => 'required',
            'formPelayanan.tglRencana' => 'nullable|date_format:d/m/Y',
            'formPelayanan.ketJenis' => 'required_if:formPelayanan.jenisPelayanan,Lainnya',
        ];
    }

    protected function messages(): array
    {
        return [
            'formPelayanan.jenisPelayanan.required' => ':attribute wajib dipilih.',
            'formPelayanan.tglRencana.date_format' => ':attribute harus dd/mm/yyyy.',
            'formPelayanan.ketJenis.required_if' => ':attribute wajib diisi bila memilih Lainnya.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formPelayanan.jenisPelayanan' => 'Jenis pelayanan',
            'formPelayanan.tglRencana' => 'Tanggal rencana',
            'formPelayanan.ketJenis' => 'Keterangan',
        ];
    }

    /**
     * Tambah entri pelayanan berkelanjutan.
     * snomedCode disimpan PER ENTRI (bukan dicari saat kirim) supaya record lama tetap
     * memakai kode saat dicatat, walau daftar opsi berubah kemudian.
     */
    public function tambahPelayanan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }
        // validate() DULU, sebelum guard lain — kalau di-guard duluan, field wajib
        // tak pernah dapat border merah.
        $this->validateWithToast();

        $jenis = trim((string) $this->formPelayanan['jenisPelayanan']);
        $snomed = DischargePlanningOptions::pelayanan($jenis);

        $this->perencanaan['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutanData'][] = [
            'id'              => (string) Str::uuid(),
            'jenisPelayanan'  => $jenis,
            'ketJenis'        => trim((string) ($this->formPelayanan['ketJenis'] ?? '')),
            'tempatFasyankes' => trim((string) ($this->formPelayanan['tempatFasyankes'] ?? '')),
            'tglRencana'      => trim((string) ($this->formPelayanan['tglRencana'] ?? '')),
            'snomedCode'      => $snomed['code'] ?? '',
            'snomedDisplay'   => $snomed['display'] ?? '',
            'petugas'         => auth()->user()->myuser_name ?? '',
            'petugasCode'     => auth()->user()->myuser_code ?? '',
            'tglPencatatan'   => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
        ];
        $this->formPelayanan = $this->defaultFormPelayanan();
        $this->store('Tambah pelayanan berkelanjutan — ' . $jenis);
    }

    public function hapusPelayanan(int $index): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }
        $rows = $this->perencanaan['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutanData'] ?? [];
        if (!isset($rows[$index])) {
            return;
        }
        $jenis = $rows[$index]['jenisPelayanan'] ?? '-';
        unset($rows[$index]);
        $this->perencanaan['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutanData'] = array_values($rows);
        $this->store('Hapus pelayanan berkelanjutan — ' . $jenis);
    }

    /** Tambah entri alat bantu. snomedCode disimpan per entri (alasan sama seperti pelayanan). */
    public function tambahAlat(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }
        $this->validateWithToast([
            'formAlat.jenisAlat' => 'required',
            'formAlat.ketAlat' => 'required_if:formAlat.jenisAlat,Lainnya',
        ], [
            'formAlat.jenisAlat.required' => ':attribute wajib dipilih.',
            'formAlat.ketAlat.required_if' => ':attribute wajib diisi bila memilih Lainnya.',
        ], [
            'formAlat.jenisAlat' => 'Jenis alat bantu',
            'formAlat.ketAlat' => 'Keterangan',
        ]);

        $jenis = trim((string) $this->formAlat['jenisAlat']);
        $snomed = DischargePlanningOptions::alatBantu($jenis);

        $this->perencanaan['dischargePlanning']['penggunaanAlatBantu']['penggunaanAlatBantuData'][] = [
            'id'            => (string) Str::uuid(),
            'jenisAlat'     => $jenis,
            'ketAlat'       => trim((string) ($this->formAlat['ketAlat'] ?? '')),
            'durasi'        => trim((string) ($this->formAlat['durasi'] ?? '')),
            'sumberAlat'    => trim((string) ($this->formAlat['sumberAlat'] ?? '')),
            'snomedCode'    => $snomed['code'] ?? '',
            'snomedDisplay' => $snomed['display'] ?? '',
            'petugas'       => auth()->user()->myuser_name ?? '',
            'petugasCode'   => auth()->user()->myuser_code ?? '',
            'tglPencatatan' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
        ];
        $this->formAlat = $this->defaultFormAlat();
        $this->store('Tambah alat bantu — ' . $jenis);
    }

    public function hapusAlat(int $index): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }
        $rows = $this->perencanaan['dischargePlanning']['penggunaanAlatBantu']['penggunaanAlatBantuData'] ?? [];
        if (!isset($rows[$index])) {
            return;
        }
        $jenis = $rows[$index]['jenisAlat'] ?? '-';
        unset($rows[$index]);
        $this->perencanaan['dischargePlanning']['penggunaanAlatBantu']['penggunaanAlatBantuData'] = array_values($rows);
        $this->store('Hapus alat bantu — ' . $jenis);
    }

    #[On('save-rm-perencanaan-ri')]
    public function store(?string $logKeterangan = null): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        try {
            DB::transaction(function () use ($logKeterangan) {
                // ← trait pattern
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $isBaru = empty($fresh['perencanaan']);
                $fresh['perencanaan'] = $this->perencanaan ?? [];
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $tl = $fresh['perencanaan']['tindakLanjut'] ?? [];
                $tlDesc = collect($this->tindakLanjutOptions)->firstWhere('tindakLanjutKode', $tl['tindakLanjutKode'] ?? '')['tindakLanjut'] ?? '-';
                $tglPulang = $tl['tglPulang'] ?? '';
                $defaultKet = ($isBaru ? 'Buat' : 'Update') . ' Perencanaan RI — ' . $tlDesc . ($tglPulang !== '' ? ' (pulang ' . $tglPulang . ')' : '');
                $this->appendAdminLogRI((int) $this->riHdrNo, $logKeterangan ?? $defaultKet, 'MR');
            });

            $this->afterSave('Perencanaan berhasil disimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function setTglPulang(): void
    {
        $this->perencanaan['tindakLanjut']['tglPulang'] = Carbon::now(config('app.timezone'))->format('d/m/Y');
    }

    public function setTglMeninggal(): void
    {
        $this->perencanaan['tindakLanjut']['tglMeninggal'] = Carbon::now(config('app.timezone'))->format('d/m/Y');
    }

    public function setTglRencana(): void
    {
        $this->formPelayanan['tglRencana'] = Carbon::now(config('app.timezone'))->format('d/m/Y');
    }

    public function updateTglPulangBPJS(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }

        // Status pulang BPJS WAJIB — dulu tombol ini tetap jalan saat Tindak Lanjut belum dipilih dan
        // statusPulang terkirim kosong. statusPulang diturunkan ulang dari kode terpilih (sumber tunggal
        // B02EncounterDischargeDisposition::OPTIONS) supaya tak bergantung pada hook yang mungkin tak terpicu.
        $opsiTerpilih = collect($this->tindakLanjutOptions)->firstWhere('tindakLanjutKode', (string) ($this->perencanaan['tindakLanjut']['tindakLanjut'] ?? ''));
        if ($opsiTerpilih === null) {
            $this->dispatch('toast', type: 'error', message: 'Pilih Tindak Lanjut dulu sebelum Update Pasien Pulang BPJS.');
            return;
        }
        $this->perencanaan['tindakLanjut']['tindakLanjutKode'] = $opsiTerpilih['tindakLanjutKode'];
        $this->perencanaan['tindakLanjut']['statusPulang'] = $opsiTerpilih['tindakLanjutKodeBpjs'];
        if (trim((string) ($this->perencanaan['tindakLanjut']['tglPulang'] ?? '')) === '') {
            $this->dispatch('toast', type: 'error', message: 'Isi Tanggal Pulang dulu sebelum Update Pasien Pulang BPJS.');
            return;
        }

        // Simpan JSON dulu sebelum kirim ke BPJS
        $this->store('Update Tgl Pulang BPJS — pulang ' . ($this->perencanaan['tindakLanjut']['tglPulang'] ?? '-'));

        $tindak = $this->perencanaan['tindakLanjut'] ?? [];

        // Cek klaim BPJS
        $klaimStatus = DB::table('rsmst_klaimtypes')
            ->where('klaim_id', $this->klaimId)
            ->value('klaim_status') ?? 'UMUM';

        if ($klaimStatus !== 'BPJS') {
            $this->dispatch('toast', type: 'error', message: 'Gagal: Klaim ini bukan BPJS.');
            return;
        }

        $noSep = $tindak['noSep'] ?? '';
        if (empty($noSep)) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: Nomor SEP belum tersedia.');
            return;
        }

        $tglSepRaw = $this->tglSep;
        if (empty($tglSepRaw)) {
            $this->dispatch('toast', type: 'error', message: 'Pembuatan SEP bukan melalui siRUS, Tgl SEP belum tersedia.');
            return;
        }

        // Konversi format tanggal dd/mm/yyyy → Y-m-d
        try {
            $tglPulang = !empty($tindak['tglPulang'])
                ? Carbon::createFromFormat('d/m/Y', $tindak['tglPulang'])->format('Y-m-d')
                : null;
            $tglMeninggal = !empty($tindak['tglMeninggal'])
                ? Carbon::createFromFormat('d/m/Y', $tindak['tglMeninggal'])->format('Y-m-d')
                : null;
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Format tanggal tidak valid: ' . $e->getMessage());
            return;
        }

        $SEPJsonReq = [
            'request' => [
                't_sep' => [
                    'noSep'             => $noSep,
                    'statusPulang'      => $tindak['statusPulang'] ?? '',
                    'noSuratMeninggal'  => $tindak['noSuratMeninggal'] ?? '',
                    'tglMeninggal'      => $tglMeninggal,
                    'tglPulang'         => $tglPulang,
                    'noLPManual'        => $tindak['noLPManual'] ?? '',
                    'user'              => 'siRUS',
                    'isKLL'             => $tindak['isKLL'] ?? 0,
                    'tglSep'            => $tglSepRaw,
                    'isAlreadyReferred' => false,
                ],
            ],
        ];

        $HttpGetBpjs = VclaimTrait::sep_updtglplg($SEPJsonReq)->getOriginalContent();

        if (($HttpGetBpjs['metadata']['code'] ?? 0) == 200) {
            $this->dispatch('toast', type: 'success', message: 'Update Tgl Pulang BPJS: ' . $HttpGetBpjs['metadata']['message']);
        } else {
            $this->dispatch('toast', type: 'error', message: 'Update Tgl Pulang BPJS: ' . ($HttpGetBpjs['metadata']['message'] ?? 'Gagal'));
        }
    }

    private function afterSave(string $msg): void
    {
        $this->incrementVersion('modal-perencanaan-ri');
        $this->dispatch('refresh-after-ri.saved', tab: 'perencanaan');
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->formPelayanan = $this->defaultFormPelayanan();
        $this->formAlat = $this->defaultFormAlat();
    }

};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-perencanaan-ri', [$riHdrNo ?? 'new']) }}"
    x-data="{
        sectionDirty: false,
        openedAt: 0,
        tab: 'perencanaan',
        markDirty() {
            if (!this.sectionDirty && Date.now() - this.openedAt > 300) {
                this.sectionDirty = true;
                this.$dispatch('section-dirty', { tab: this.tab });
            }
        },
    }"
    x-init="
        openedAt = Date.now();
        window.addEventListener('refresh-after-ri.saved', (e) => {
        // hanya bereaksi pada save tab sendiri — kalau tidak, save tab lain ikut
        // menghapus penanda dirty tab ini padahal isinya belum tersimpan
        const savedTab = e.detail?.tab;
        if (savedTab && savedTab !== 'perencanaan') return;
            sectionDirty = false;
            openedAt = Date.now();
            $dispatch('section-clean', { tab: tab });
        });
    "
    x-on:input="markDirty()"
    x-on:change="markDirty()">

    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 mb-2 rounded-lg
                    bg-amber-50 border border-amber-200 text-amber-800
                    dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-300 text-sm">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
            Pasien sudah pulang — form dalam mode <strong>read-only</strong>.
        </div>
    @endif

    {{-- ── TINDAK LANJUT ── --}}
    <x-border-form title="Tindak Lanjut / Rencana Pulang" align="start" bgcolor="bg-surface-soft">
        <div class="mt-3 space-y-4">

            {{-- Radio tindak lanjut --}}
            <div>
                <x-input-label value="Tindak Lanjut *" />
                {{-- Kartu-tombol, BUKAN x-radio-button: radio bersarang di label-nya sendiri double-fire di
                     dalam modal + morph (klik pertama ter-reset → petugas harus klik pilihan lain lalu balik,
                     2026-10-28). Pilihan diturunkan dari properti; seluruh kartu bisa diklik. --}}
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach ($tindakLanjutOptions as $opt)
                        @php $terpilih = (string) ($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === (string) $opt['tindakLanjutKode']; @endphp
                        <button type="button" wire:click="pilihTindakLanjut('{{ $opt['tindakLanjutKode'] }}')" @disabled($isFormLocked)
                            wire:key="tindak-lanjut-ri-{{ $opt['tindakLanjutKode'] }}"
                            class="flex items-center gap-2 p-3 text-sm border rounded-lg transition-colors disabled:opacity-50 disabled:cursor-not-allowed {{ $terpilih
                                ? 'border-brand-green bg-brand-green/10 text-ink dark:border-brand-green/50 dark:bg-brand-green/10 dark:text-gray-100'
                                : 'border-hairline bg-canvas text-body hover:bg-surface-soft dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-gray-800' }}">
                            <span class="flex items-center justify-center w-4 h-4 border rounded-full shrink-0 {{ $terpilih ? 'border-brand-green' : 'border-gray-400 dark:border-gray-500' }}">
                                @if ($terpilih)
                                    <span class="w-2 h-2 rounded-full bg-brand-green"></span>
                                @endif
                            </span>
                            {{ $opt['tindakLanjut'] }}
                        </button>
                    @endforeach
                </div>
                @if (empty($perencanaan['tindakLanjut']['tindakLanjut']) && !$isFormLocked)
                    <p class="mt-1 text-xs text-warning-deep dark:text-amber-200">Belum dipilih — wajib sebelum Update Pasien Pulang BPJS.</p>
                @endif
                @if (!empty($perencanaan['tindakLanjut']['tindakLanjut']))
                    <p class="mt-1 text-xs text-muted">
                        Kode SNOMED: <span
                            class="font-mono">{{ $perencanaan['tindakLanjut']['tindakLanjutKode'] ?? '-' }}</span>
                        | Status BPJS: <span
                            class="font-mono">{{ $perencanaan['tindakLanjut']['statusPulang'] ?? '-' }}</span>
                    </p>
                @endif
            </div>

            {{-- Rujukan Berbasis Kompetensi Ranap (SATUSEHAT FHIR langsung) — Pulang Pindah / Rujuk --}}
            @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === '306206005')
                <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                    <livewire:pages::transaksi.ri.emr-ri.rujukan-kompetensi.rm-rujukan-kompetensi-fhir-ri-actions
                        :riHdrNo="$riHdrNo" wire:key="rm-rujukan-kompetensi-fhir-ri-{{ $riHdrNo }}" />
                </div>
            @endif

            {{-- Rujukan poli RS lain (SISRUTE) — pasien pulang ranap bisa dirujuk
                 untuk rawat jalan di RS lain, jalurnya lewat BPJS, bukan FHIR. --}}
            @if (($perencanaan['tindakLanjut']['tindakLanjut'] ?? '') === '306206005')
                <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                    <livewire:pages::transaksi.ri.emr-ri.rujukan-kompetensi.rm-rujukan-kompetensi-ri-actions
                        :riHdrNo="$riHdrNo" wire:key="rm-rujukan-kompetensi-ri-{{ $riHdrNo }}" />
                </div>
            @endif

            {{-- Pintasan ke dokumen yang sudah ada (x-tindak-lanjut.pintasan-dokumen): Meninggal → Surat Kematian,
                 APS → Pulang APS (Modul Dokumen, langsung di tabnya); pulang biasa → SKDP RI (kontrol pasca rawat). --}}
            @php $kodeTindakLanjutRi = (string) ($perencanaan['tindakLanjut']['tindakLanjut'] ?? ''); @endphp
            @if ($kodeTindakLanjutRi === '419099009')
                <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                    <x-tindak-lanjut.pintasan-dokumen judul="Surat Keterangan Kematian"
                        deskripsi="Surat kematian pasien di Modul Dokumen."
                        event="emr-ri.modul-dokumen.open" :parameter="['riHdrNo' => $riHdrNo, 'tab' => 'suratKematian']"
                        :nonaktif="!$riHdrNo" />
                </div>
            @endif
            @if ($kodeTindakLanjutRi === '266707007')
                <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                    <x-tindak-lanjut.pintasan-dokumen judul="Pulang APS"
                        deskripsi="Pernyataan pulang atas permintaan sendiri di Modul Dokumen."
                        event="emr-ri.modul-dokumen.open" :parameter="['riHdrNo' => $riHdrNo, 'tab' => 'pulangAps']"
                        :nonaktif="!$riHdrNo" />
                </div>
            @endif
            {{-- Tab SKDP hanya ada untuk pasien BPJS (emr-ri-isi: @if ($isBPJSRi)). --}}
            @if ($isBPJS && in_array($kodeTindakLanjutRi, ['371827001', '371828006'], true))
                <div class="pt-2 border-t border-hairline-soft dark:border-gray-700">
                    <x-tindak-lanjut.pintasan-dokumen judul="Surat Kontrol (SKDP)"
                        deskripsi="Jadwal kontrol pasca rawat inap (tab Surat Kontrol)."
                        klikAlpine="requestSwitchTab('skdp')" tombol="Buka Tab Surat Kontrol"
                        :nonaktif="!$riHdrNo" />
                </div>
            @endif

            <div class="grid grid-cols-2 gap-3">
                {{-- Tanggal Pulang --}}
                <div>
                    <x-input-label value="Tanggal Pulang" />
                    <div class="flex gap-2 mt-1">
                        <x-text-input wire:model.live="perencanaan.tindakLanjut.tglPulang" class="flex-1"
                            placeholder="dd/mm/yyyy" :disabled="$isFormLocked" />
                        @if (!$isFormLocked)
                            <x-secondary-button wire:click="setTglPulang" type="button" class="text-xs"><x-ikon nama="waktu" ukuran="w-3.5 h-3.5" /> Hari
                                Ini</x-secondary-button>
                        @endif
                    </div>
                </div>

                {{-- Keterangan --}}
                <div>
                    <x-input-label value="Keterangan Tindak Lanjut" />
                    <x-text-input wire:model.live="perencanaan.tindakLanjut.keteranganTindakLanjut"
                        class="w-full mt-1" :disabled="$isFormLocked" />
                </div>
            </div>

            {{-- Jika Meninggal (statusPulang: 4) --}}
            @if (($perencanaan['tindakLanjut']['statusPulang'] ?? '') == 4)
                <div class="grid grid-cols-2 gap-3 p-3 rounded-lg bg-red-50 border border-red-200">
                    <div>
                        <x-input-label value="No. Surat Keterangan Meninggal *" />
                        <x-text-input wire:model.live="perencanaan.tindakLanjut.noSuratMeninggal"
                            class="w-full mt-1" :disabled="$isFormLocked" placeholder="Wajib diisi jika meninggal" />
                        <p class="mt-1 text-sm text-muted dark:text-gray-400">
                            Terisi otomatis (stempel waktu) saat status Meninggal dipilih. Boleh diganti bila RS
                            memakai nomor sendiri. Dikirim ke BPJS saat update pulang SEP.
                        </p>
                    </div>
                    <div>
                        <x-input-label value="Tanggal Meninggal *" />
                        <div class="flex gap-2 mt-1">
                            <x-text-input wire:model.live="perencanaan.tindakLanjut.tglMeninggal"
                                class="flex-1" placeholder="dd/mm/yyyy" :disabled="$isFormLocked" />
                            @if (!$isFormLocked)
                                <x-now-button wire:click="setTglMeninggal" />
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            {{-- Jika KLL (Kecelakaan Lalu Lintas) --}}
            @if ($kasusPolisi)
                <div class="p-3 rounded-lg bg-yellow-50 border border-yellow-200">
                    <div>
                        <x-input-label value="No. Laporan Polisi (KLL) *" />
                        <x-text-input wire:model.live="perencanaan.tindakLanjut.noLPManual"
                            class="w-full mt-1" :disabled="$isFormLocked" placeholder="Wajib diisi untuk kasus KLL" />
                    </div>
                </div>
            @endif

            {{-- BPJS: No SEP + Tombol Update Pulang — hide untuk Dokter (domain Perawat) --}}
            @if ($isBPJS && !auth()->user()->hasRole('Dokter'))
                <div class="p-3 rounded-lg bg-blue-50 border border-blue-200">
                    <div>
                        <x-input-label value="No. SEP" />
                        <div class="flex gap-2 mt-1">
                            <x-text-input wire:model.live="perencanaan.tindakLanjut.noSep"
                                class="flex-1 font-mono" :disabled="$isFormLocked" />
                            @if (!$isFormLocked)
                                <x-confirm-button variant="primary" action="updateTglPulangBPJS()" title="Update Pasien Pulang BPJS"
                                    message="Kirim update tanggal pulang ke BPJS?" confirmText="Ya, kirim" cancelText="Batal">
                                    <x-ikon nama="kirim" /> Update Pasien Pulang BPJS
                                </x-confirm-button>
                            @endif
                        </div>
                        <p class="mt-1 text-xs text-muted">
                            Status Pulang: <span class="font-mono">{{ $perencanaan['tindakLanjut']['statusPulang'] ?? '-' }}</span>
                            (1: Atas Persetujuan Dokter, 3: Atas Permintaan Sendiri, 4: Meninggal, 5: Lain-lain)
                        </p>
                    </div>
                </div>
            @endif

        </div>
    </x-border-form>

    {{-- ── KONDISI SAAT KELUAR & PROGNOSIS (Playbook RI bab 26 & 23) — dikirim ke Satu Sehat, kode SNOMED
         tetap dari C09ConditionKondisiPulang / Prognosis (tanpa coding). Buka-tutup seperti RJ: tertutup, terbuka sendiri
         bila salah satunya sudah dipilih. ── --}}
    <x-border-form :title="__('Kondisi Saat Keluar & Prognosis')" :collapsible="true" padding="p-3"
        :open="filled($perencanaan['kondisiPulang']['kondisiPulang'] ?? null) || filled($perencanaan['prognosis']['prognosis'] ?? null)">
        <div class="space-y-3">
            <div>
                <x-input-label value="Kondisi Saat Keluar" />
                <div class="flex flex-wrap mt-1 gap-x-4 gap-y-1">
                    @foreach (array_keys(\App\Support\Terminologi\C09ConditionKondisiPulang::OPTIONS) as $kondisi)
                        <x-radio-button :label="$kondisi" :value="$kondisi" name="kondisiPulang-ri"
                            wire:model.live="perencanaan.kondisiPulang.kondisiPulang" :disabled="$isFormLocked" />
                    @endforeach
                </div>
            </div>
            <div>
                <x-input-label value="Prognosis" />
                <div class="flex flex-wrap mt-1 gap-x-4 gap-y-1">
                    @foreach (array_keys(\App\Support\Terminologi\C11ClinicalImpressionPrognosis::OPTIONS) as $prognosis)
                        <x-radio-button :label="$prognosis" :value="$prognosis" name="prognosis-ri"
                            wire:model.live="perencanaan.prognosis.prognosis" :disabled="$isFormLocked" />
                    @endforeach
                </div>
                <x-text-input wire:model.live="perencanaan.prognosis.keteranganPrognosis" :disabled="$isFormLocked"
                    placeholder="Keterangan prognosis (opsional), mis. baik bila patuh minum obat" class="w-full mt-2" />
            </div>
        </div>
    </x-border-form>

    {{-- ── DISCHARGE PLANNING ── --}}
    <x-border-form title="Discharge Planning" align="start" bgcolor="bg-surface-soft">
        <div class="mt-3 grid grid-cols-2 gap-4">
            <div>
                <x-input-label value="Pelayanan Berkelanjutan" />
                <div class="mt-2 flex gap-4">
                    @foreach (['Ada', 'Tidak Ada'] as $opt)
                        <x-radio-button :label="$opt" :value="$opt" name="pelayananBerkelanjutan"
                            wire:model.live="perencanaan.dischargePlanning.pelayananBerkelanjutan.pelayananBerkelanjutan"
                            :disabled="$isFormLocked" />
                    @endforeach
                </div>
                @if (
                    ($perencanaan['dischargePlanning']['pelayananBerkelanjutan']['pelayananBerkelanjutan'] ?? '') ===
                        'Ada')
                    {{-- Entri terstruktur: tiap baris membawa kode SNOMED-nya sendiri (untuk CarePlan). --}}
                    <div class="mt-3 space-y-2 rounded-lg border border-hairline p-3 dark:border-gray-700">
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <x-input-label value="Jenis Pelayanan *" />
                                <x-select-input wire:model="formPelayanan.jenisPelayanan" class="mt-1 w-full"
                                    :error="$errors->has('formPelayanan.jenisPelayanan')" :disabled="$isFormLocked">
                                    <option value="">-- pilih --</option>
                                    @foreach (\App\Support\Options\DischargePlanningOptions::PELAYANAN as $opt)
                                        <option value="{{ $opt['label'] }}">{{ $opt['label'] }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('formPelayanan.jenisPelayanan')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Tanggal Rencana" />
                                <div class="mt-1 flex gap-2">
                                    <x-text-input wire:model="formPelayanan.tglRencana" class="flex-1"
                                        :error="$errors->has('formPelayanan.tglRencana')" placeholder="dd/mm/yyyy"
                                        :disabled="$isFormLocked" />
                                    @if (!$isFormLocked)
                                        <x-now-button wire:click="setTglRencana" />
                                    @endif
                                </div>
                                <x-input-error :messages="$errors->get('formPelayanan.tglRencana')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Tempat / Fasyankes" />
                                <x-text-input wire:model="formPelayanan.tempatFasyankes" class="mt-1 w-full"
                                    placeholder="mis. Puskesmas Ngunut" :disabled="$isFormLocked" />
                            </div>
                            <div>
                                <x-input-label value="Keterangan" />
                                <x-text-input wire:model="formPelayanan.ketJenis" class="mt-1 w-full"
                                    :error="$errors->has('formPelayanan.ketJenis')" placeholder="wajib diisi bila Lainnya"
                                    :disabled="$isFormLocked" />
                                <x-input-error :messages="$errors->get('formPelayanan.ketJenis')" class="mt-1" />
                            </div>
                        </div>
                        <x-secondary-button type="button" wire:click="tambahPelayanan" wire:loading.attr="disabled"
                            :disabled="$isFormLocked" class="text-xs"><x-ikon nama="tambah" ukuran="w-3.5 h-3.5" /> Tambah Pelayanan</x-secondary-button>
                    </div>

                    @php
                        $rowsPelayanan =
                            $perencanaan['dischargePlanning']['pelayananBerkelanjutan'][
                                'pelayananBerkelanjutanData'
                            ] ?? [];
                    @endphp
                    @if (count($rowsPelayanan) > 0)
                        <div class="mt-2 overflow-x-auto rounded-lg border border-hairline dark:border-gray-700">
                            <table class="ds-table">
                                <thead>
                                    <tr class="text-left">
                                        <th class="min-w-[10rem]">Jenis Pelayanan</th>
                                        <th class="min-w-[11rem]">Tempat / Tgl Rencana</th>
                                        <th class="min-w-[8rem]">Keterangan</th>
                                        <th class="ds-c">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rowsPelayanan as $i => $row)
                                        <tr>
                                            <td>
                                                <div class="ds-td-strong">{{ $row['jenisPelayanan'] ?? '-' }}</div>
                                                @if (!empty($row['snomedCode']))
                                                    <div class="ds-td-meta">{{ $row['snomedCode'] }}</div>
                                                @endif
                                            </td>
                                            <td>
                                                <div>{{ $row['tempatFasyankes'] ?: '-' }}</div>
                                                @if (!empty($row['tglRencana']))
                                                    <div class="ds-td-meta">{{ $row['tglRencana'] }}</div>
                                                @endif
                                            </td>
                                            <td>{{ $row['ketJenis'] ?: '-' }}</td>
                                            <td class="ds-c">
                                                @if (!$isFormLocked)
                                                    <x-hapus-button :action="'hapusPelayanan(' . $i . ')'" title="Hapus Pelayanan" :message="'Yakin hapus ' . ($row['jenisPelayanan'] ?? 'entri ini') . '?'" />
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif
            </div>
            <div>
                <x-input-label value="Penggunaan Alat Bantu" />
                <div class="mt-2 flex gap-4">
                    @foreach (['Ada', 'Tidak Ada'] as $opt)
                        <x-radio-button :label="$opt" :value="$opt" name="penggunaanAlatBantu"
                            wire:model.live="perencanaan.dischargePlanning.penggunaanAlatBantu.penggunaanAlatBantu"
                            :disabled="$isFormLocked" />
                    @endforeach
                </div>
                @if (($perencanaan['dischargePlanning']['penggunaanAlatBantu']['penggunaanAlatBantu'] ?? '') === 'Ada')
                    {{-- Entri terstruktur: tiap baris membawa kode SNOMED-nya sendiri (untuk CarePlan). --}}
                    <div class="mt-3 space-y-2 rounded-lg border border-hairline p-3 dark:border-gray-700">
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <x-input-label value="Jenis Alat Bantu *" />
                                <x-select-input wire:model="formAlat.jenisAlat" class="mt-1 w-full"
                                    :error="$errors->has('formAlat.jenisAlat')" :disabled="$isFormLocked">
                                    <option value="">-- pilih --</option>
                                    @foreach (\App\Support\Options\DischargePlanningOptions::ALAT_BANTU as $opt)
                                        <option value="{{ $opt['label'] }}">{{ $opt['label'] }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('formAlat.jenisAlat')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="Sumber Alat" />
                                <x-select-input wire:model="formAlat.sumberAlat" class="mt-1 w-full"
                                    :disabled="$isFormLocked">
                                    <option value="">-- pilih --</option>
                                    @foreach (\App\Support\Options\DischargePlanningOptions::SUMBER_ALAT as $opt)
                                        <option value="{{ $opt }}">{{ $opt }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                            <div>
                                <x-input-label value="Durasi Penggunaan" />
                                <x-text-input wire:model="formAlat.durasi" class="mt-1 w-full"
                                    placeholder="mis. 2 minggu / seterusnya" :disabled="$isFormLocked" />
                            </div>
                            <div>
                                <x-input-label value="Keterangan" />
                                <x-text-input wire:model="formAlat.ketAlat" class="mt-1 w-full"
                                    :error="$errors->has('formAlat.ketAlat')" placeholder="wajib diisi bila Lainnya"
                                    :disabled="$isFormLocked" />
                                <x-input-error :messages="$errors->get('formAlat.ketAlat')" class="mt-1" />
                            </div>
                        </div>
                        <x-secondary-button type="button" wire:click="tambahAlat" wire:loading.attr="disabled"
                            :disabled="$isFormLocked" class="text-xs"><x-ikon nama="tambah" ukuran="w-3.5 h-3.5" /> Tambah Alat Bantu</x-secondary-button>
                    </div>

                    @php
                        $rowsAlat =
                            $perencanaan['dischargePlanning']['penggunaanAlatBantu'][
                                'penggunaanAlatBantuData'
                            ] ?? [];
                    @endphp
                    @if (count($rowsAlat) > 0)
                        <div class="mt-2 overflow-x-auto rounded-lg border border-hairline dark:border-gray-700">
                            <table class="ds-table">
                                <thead>
                                    <tr class="text-left">
                                        <th class="min-w-[10rem]">Jenis Alat Bantu</th>
                                        <th class="min-w-[8rem]">Sumber Alat</th>
                                        <th class="min-w-[7rem]">Durasi</th>
                                        <th class="min-w-[8rem]">Keterangan</th>
                                        <th class="ds-c">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rowsAlat as $i => $row)
                                        <tr>
                                            <td>
                                                <div class="ds-td-strong">{{ $row['jenisAlat'] ?? '-' }}</div>
                                                @if (!empty($row['snomedCode']))
                                                    <div class="ds-td-meta">{{ $row['snomedCode'] }}</div>
                                                @endif
                                            </td>
                                            <td>{{ $row['sumberAlat'] ?: '-' }}</td>
                                            <td>{{ $row['durasi'] ?: '-' }}</td>
                                            <td>{{ $row['ketAlat'] ?: '-' }}</td>
                                            <td class="ds-c">
                                                @if (!$isFormLocked)
                                                    <x-hapus-button :action="'hapusAlat(' . $i . ')'" title="Hapus Alat Bantu" :message="'Yakin hapus ' . ($row['jenisAlat'] ?? 'entri ini') . '?'" />
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif
            </div>
        </div>
    </x-border-form>

</div>

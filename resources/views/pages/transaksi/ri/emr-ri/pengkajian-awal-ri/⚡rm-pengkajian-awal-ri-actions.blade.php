<?php
// resources/views/pages/transaksi/ri/emr-ri/pengkajian-awal/rm-pengkajian-awal-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Livewire\Attributes\On;
use App\Support\Options\PengkajianAwalRiOptions;

new class extends Component {
    use EmrRITrait, EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public bool $isReadOnlyByRole = false; // true jika user bukan Perawat/Admin — dokter boleh lihat tapi tidak edit/simpan
    public ?string $riHdrNo = null;
    /**
     * IRISAN dokumen: hanya cabang `pengkajianAwalPasienRawatInap` — sekaligus model form
     * (jalur validasi & wire:model kini `pengkajianAwal.*`).
     */
    public array $pengkajianAwal = [];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->pengkajianAwal = $data['pengkajianAwalPasienRawatInap'] ?? [];
    }
    protected array $renderAreas = ['modal-pengkajian-awal-ri'];

    public array $pengkajianAwalDefault = [
        'bagian1DataUmum' => [
            'kondisiSaatMasuk' => '',
            'asalPasien' => ['pilihan' => '', 'keterangan' => ''],
            'diagnosaMasuk' => '',
            'dpjp' => '',
            'barangBerharga' => ['pilihan' => '', 'catatan' => ''],
            'alatBantu' => ['pilihan' => '', 'keterangan' => '', 'catatan' => ''],
        ],
        'bagian2RiwayatPasien' => [
            'riwayatPenyakitOperasiCedera' => ['pilihan' => '', 'keterangan' => '', 'deskripsi' => ''],
            'kebiasaan' => [
                'merokok' => ['pilihan' => '', 'detail' => ['jenis' => '', 'jumlahPerHari' => '']],
                'alkoholObat' => ['pilihan' => '', 'detail' => ['jenis' => '', 'jumlahPerHari' => '']],
            ],
            'vaksinasi' => ['influenza' => ['pilihan' => ''], 'pneumonia' => ['pilihan' => '']],
            'riwayatKeluarga' => ['pilihan' => '', 'keterangan' => ''],
        ],
        'bagian3PsikososialDanEkonomi' => [
            'agamaKepercayaan' => ['pilihan' => '', 'keterangan' => ''],
            'statusPernikahan' => ['pilihan' => ''],
            'tempatTinggal' => ['pilihan' => '', 'keterangan' => ''],
            'aktivitas' => ['pilihan' => ''],
            'statusEmosional' => ['pilihan' => '', 'keterangan' => ''],
            'keluargaDekat' => ['nama' => '', 'hubungan' => '', 'telp' => ''],
            'informasiDidapatDari' => ['pilihan' => '', 'keterangan' => ''],
            // Nilai kebudayaan yang dipercaya pasien — toggle ya/tidak (standar tidak), keterangan bila ya.
            'nilaiKebudayaan' => ['pilihan' => 'tidak', 'keterangan' => ''],
            // Hambatan komunikasi/edukasi — toggle ya/tidak (standar tidak), jenis & keterangan bila ya.
            'identifikasiHambatan' => ['pilihan' => 'tidak', 'jenis' => '', 'keterangan' => '', 'tindakLanjut' => ''],
        ],
        'bagian4PemeriksaanFisik' => [
            'tandaVital' => [
                'sistolik' => '',
                'distolik' => '',
                'frekuensiNafas' => '',
                'frekuensiNadi' => '',
                'suhu' => '',
                'spo2' => '',
                'gda' => '',
                'tb' => '',
                'bb' => '',
            ],
            'keluhanUtama' => '',
            'pemeriksaanSistemOrgan' => [
                'mataTelingaHidungTenggorokan' => ['pilihan' => '', 'keterangan' => ''],
                'paru' => ['pilihan' => '', 'keterangan' => ''],
                'jantung' => ['pilihan' => '', 'keterangan' => ''],
                'neurologi' => ['tingkatKesadaran' => ['pilihan' => ''], 'gcs' => ''],
                'gastrointestinal' => ['pilihan' => '', 'keterangan' => ''],
                'genitourinaria' => ['pilihan' => '', 'keterangan' => ''],
                'muskuloskeletalDanKulit' => ['pilihan' => '', 'keterangan' => ''],
            ],
        ],
        'bagian5CatatanDanTandaTangan' => [
            'catatanUmum' => '',
            'rumusanMasalah' => '',
            // Diagnosa keperawatan versi tulisan perawat, pendamping Rumusan Masalah.
            'diagnosaKeperawatan' => '',
            'petugasPengkaji' => '',
            'petugasPengkajiCode' => '',
            'jamPengkaji' => '',
        ],
        'levelingDokter' => [],
    ];

    public array $levelingDokter = [
        'drId' => '',
        'drName' => '',
        'poliId' => '',
        'poliDesc' => '',
        'tglEntry' => '',
        'levelDokter' => 'Utama',
    ];

    /**
     * riHdrNo datang lewat PROP dari induk (anak lahir di dalam @if($riHdrNo)), bukan lagi
     * lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk reloadEvent tab & pemanggil lain.
     */
    public function mount(?string $riHdrNo = null): void
    {
        $this->registerAreas(['modal-pengkajian-awal-ri']);

        if (filled($riHdrNo)) {
            $this->open($riHdrNo);
        }
    }

    /**
     * Copy fields perawat dari kunjungan UGD (sumber) ke Pengkajian Awal RI ini.
     * Triggered dari rekam-medis-display saat user klik "Copy Asesmen Perawat" di row UGD.
     *
     * Yang di-copy:
     * - Keluhan Utama → bagian4PemeriksaanFisik.keluhanUtama
     * - Tanda Vital (sistolik/distolik/nadi/nafas/suhu/spo2/gda) → bagian4PemeriksaanFisik.tandaVital.*
     * - BB & TB (dari pemeriksaan.nutrisi) → bagian4PemeriksaanFisik.tandaVital.{bb,tb}
     *
     * Mode: FILL-ONLY — hanya isi field yang masih KOSONG di RI.
     * Field RI yang sudah ada nilainya TIDAK akan ditimpa (jaga kerja perawat sebelumnya).
     * Kalau perawat mau ganti, edit manual.
     *
     * Catatan: hasil copy hanya update memory state — user wajib klik tombol "Simpan"
     * untuk persist ke datadaftarri_json.
     */
    #[On('request-copy-assessment-from-ugd-perawat')]
    public function copyFromUGDPerawat(int $rjNoUGD): void
    {
        if (!$this->riHdrNo) {
            $this->dispatch('toast', type: 'error', message: 'Buka Pengkajian Awal terlebih dahulu sebelum copy.');
            return;
        }

        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return;
        }

        // Fetch data UGD via trait helper
        $ugd = $this->findDataUGD($rjNoUGD);
        if (empty($ugd)) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }

        // Pastikan target struct sudah init
        $this->pengkajianAwal ??= $this->pengkajianAwalDefault;
        $this->pengkajianAwal['bagian4PemeriksaanFisik'] ??= [];
        $this->pengkajianAwal['bagian4PemeriksaanFisik']['tandaVital'] ??= [];

        $b4 = &$this->pengkajianAwal['bagian4PemeriksaanFisik'];

        $copied = 0;
        $skipped = 0;

        // Helper closure: fill-only — hanya set kalau target masih kosong DAN source ada nilai
        $fill = function (string &$target, string $sourceVal) use (&$copied, &$skipped): void {
            $sourceVal = trim($sourceVal);
            if ($sourceVal === '') {
                return; // source kosong, skip
            }
            if (trim($target) !== '') {
                $skipped++;
                return; // target sudah ada nilai, jaga
            }
            $target = $sourceVal;
            $copied++;
        };

        // 1) Keluhan Utama
        $b4['keluhanUtama'] ??= '';
        $fill($b4['keluhanUtama'], (string) data_get($ugd, 'anamnesa.keluhanUtama.keluhanUtama', ''));

        // 2) Tanda Vital
        $ttv = data_get($ugd, 'pemeriksaan.tandaVital', []);
        foreach (['sistolik', 'distolik', 'frekuensiNadi', 'frekuensiNafas', 'suhu', 'spo2', 'gda'] as $field) {
            $b4['tandaVital'][$field] ??= '';
            $fill($b4['tandaVital'][$field], (string) data_get($ttv, $field, ''));
        }

        // 3) BB & TB dari nutrisi
        $b4['tandaVital']['bb'] ??= '';
        $b4['tandaVital']['tb'] ??= '';
        $fill($b4['tandaVital']['bb'], (string) data_get($ugd, 'pemeriksaan.nutrisi.bb', ''));
        $fill($b4['tandaVital']['tb'], (string) data_get($ugd, 'pemeriksaan.nutrisi.tb', ''));

        unset($b4);

        $this->incrementVersion('modal-pengkajian-awal-ri');

        $msg = "Asesmen UGD: {$copied} field disalin";
        if ($skipped > 0) {
            $msg .= ", {$skipped} field di-skip (sudah ada nilai)";
        }
        $msg .= '. Klik Simpan untuk persist.';
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    #[On('open-rm-pengkajian-awal-ri')]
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
        $this->pengkajianAwal ??= $this->pengkajianAwalDefault;
        // Entri lama (sebelum 2026-09-15) belum punya node nilaiKebudayaan → isi standar "tidak".
        $this->pengkajianAwal['bagian3PsikososialDanEkonomi']['nilaiKebudayaan'] ??= ['pilihan' => 'tidak', 'keterangan' => ''];
        // Entri lama (sebelum 2026-09-16) belum punya node identifikasiHambatan → isi standar "tidak".
        $this->pengkajianAwal['bagian3PsikososialDanEkonomi']['identifikasiHambatan'] ??= ['pilihan' => 'tidak', 'jenis' => '', 'keterangan' => '', 'tindakLanjut' => ''];
        // Entri yang sudah punya node hambatan tapi belum punya tindakLanjut (ditambah belakangan).
        $this->pengkajianAwal['bagian3PsikososialDanEkonomi']['identifikasiHambatan']['tindakLanjut'] ??= '';
        // Entri lama belum punya diagnosaKeperawatan di bagian 5.
        $this->pengkajianAwal['bagian5CatatanDanTandaTangan']['diagnosaKeperawatan'] ??= '';

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo); // ← trait

        // Lock untuk role bukan Perawat/Admin: Dokter boleh lihat tapi tidak edit/simpan
        $this->isReadOnlyByRole = !auth()
            ->user()
            ->hasAnyRole(['Perawat', 'Admin']);

        $this->incrementVersion('modal-pengkajian-awal-ri');
    }

    #[On('save-rm-pengkajian-awal-ri')]
    public function save(?string $logKeterangan = null): bool
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return false;
        }

        // Guard role: Dokter tidak boleh simpan Pengkajian Awal Perawat
        if ($this->isReadOnlyByRole) {
            $this->dispatch('toast', type: 'warning', message: 'Hanya Perawat/Admin yang dapat menyimpan Pengkajian Awal Perawat.');
            return false;
        }

        try {
            DB::transaction(function () use ($logKeterangan) {
                // ← trait pattern
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $isBaru = empty($fresh['pengkajianAwalPasienRawatInap']);
                $fresh['pengkajianAwalPasienRawatInap'] = $this->pengkajianAwal ?? [];
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, $logKeterangan ?? ($isBaru ? 'Buat' : 'Update') . ' Pengkajian Awal RI', 'MR');
            });
            $this->afterSave('Pengkajian Awal berhasil disimpan.');

            return true;
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }

        return false;
    }

    public function setPetugasPengkaji(): void
    {
        if (
            !auth()
                ->user()
                ->hasAnyRole(['Perawat', 'Admin'])
        ) {
            $this->dispatch('toast', type: 'error', message: 'Hanya Perawat / Admin yang dapat melakukan TTD.');
            return;
        }

        $this->pengkajianAwal['bagian5CatatanDanTandaTangan']['petugasPengkaji'] = auth()->user()->myuser_name;
        $this->pengkajianAwal['bagian5CatatanDanTandaTangan']['petugasPengkajiCode'] = auth()->user()->myuser_code;
        $this->pengkajianAwal['bagian5CatatanDanTandaTangan']['jamPengkaji'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
        $tersimpan = $this->save();

        // SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): Pengkajian Awal SAH → tanda vital awal + status emosional
        // (Encounter & Episode RI pengaman bila belum ada). TTD ulang sesudah Buka Kunci aman: worker hanya mengirim yang berubah.
        if ($tersimpan && !AntreanSatuSehat::jadwalkanPemicuRi((string) $this->riHdrNo, 'ttd-pengkajian-awal')) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    /* ===============================
     | BUKA KUNCI TTD (Gate ri.dokumen.bukaKunci) — cabut TTD petugas pengkaji.
     | Hanya 3 key TTD yang dikosongkan di DB; isi pengkajian di layar yang belum
     | disimpan tidak ikut ditimpa.
     =============================== */
    public function bukaKunciTtd(): void
    {
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci TTD.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $penandaTangan = (string) data_get($fresh, 'pengkajianAwalPasienRawatInap.bagian5CatatanDanTandaTangan.petugasPengkaji', '');
                if ($penandaTangan === '') {
                    throw new \RuntimeException('Pengkajian Awal belum ditandatangani.');
                }

                foreach (['petugasPengkaji', 'petugasPengkajiCode', 'jamPengkaji'] as $key) {
                    $fresh['pengkajianAwalPasienRawatInap']['bagian5CatatanDanTandaTangan'][$key] = '';
                }
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);

                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci TTD Pengkajian Awal RI oleh ' . $pembukaKunci . ' - TTD ' . $penandaTangan . ' dicabut', 'MR');
            });

            foreach (['petugasPengkaji', 'petugasPengkajiCode', 'jamPengkaji'] as $key) {
                $this->pengkajianAwal['bagian5CatatanDanTandaTangan'][$key] = '';
            }
            $this->incrementVersion('modal-pengkajian-awal-ri');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD petugas pengkaji dicabut.');
        } catch (\RuntimeException $exception) {
            $this->dispatch('toast', type: 'error', message: $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $exception->getMessage());
        }
    }

    #[On('lov.selected.leveling-dokter-ri')]
    public function onDokterSelected(string $target, array $payload): void
    {
        $this->levelingDokter['drId'] = $payload['dr_id'] ?? '';
        $this->levelingDokter['drName'] = $payload['dr_name'] ?? '';
        $this->levelingDokter['poliId'] = $payload['poli_id'] ?? '';
        $this->levelingDokter['poliDesc'] = $payload['poli_desc'] ?? '';

        $sudahAdaUtama = collect($this->pengkajianAwal['levelingDokter'] ?? [])->contains('levelDokter', 'Utama');

        $this->levelingDokter['levelDokter'] = $sudahAdaUtama ? 'RawatGabung' : 'Utama';
    }

    protected function rules(): array
    {
        return [
            'levelingDokter.drId' => 'required|string|max:10',
            'levelingDokter.drName' => 'required|string|max:200',
            'levelingDokter.poliId' => 'required|string|max:10',
            'levelingDokter.poliDesc' => 'required|string|max:50',
            'levelingDokter.levelDokter' => 'required|in:Utama,RawatGabung',
        ];
    }

    protected function messages(): array
    {
        return [
            'levelingDokter.drId.required' => ':attribute wajib dipilih.',
            'levelingDokter.drId.max' => ':attribute maksimal :max karakter.',
            'levelingDokter.poliId.required' => ':attribute wajib dipilih.',
            'levelingDokter.poliId.max' => ':attribute maksimal :max karakter.',
            'levelingDokter.levelDokter.required' => ':attribute wajib dipilih.',
            'levelingDokter.levelDokter.in' => ':attribute tidak valid.',
            'levelingDokter.drName.max' => ':attribute maksimal :max karakter.',
            'levelingDokter.drName.required' => ':attribute wajib diisi.',
            'levelingDokter.poliDesc.max' => ':attribute maksimal :max karakter.',
            'levelingDokter.poliDesc.required' => ':attribute wajib diisi.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'levelingDokter.drId' => 'Dokter',
            'levelingDokter.drName' => 'Dokter',
            'levelingDokter.poliId' => 'Poli',
            'levelingDokter.poliDesc' => 'Poli',
            'levelingDokter.levelDokter' => 'Level dokter',
        ];
    }

    public function addLevelingDokter(): void
    {
        $this->levelingDokter['tglEntry'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $this->validateWithToast();

        $existing = collect($this->pengkajianAwal['levelingDokter'] ?? [])
            ->where('drId', $this->levelingDokter['drId'])
            ->count();

        if ($existing) {
            $this->dispatch('toast', type: 'error', message: 'Dokter sudah ada dalam daftar.');
            return;
        }

        $this->pengkajianAwal['levelingDokter'][] = [
            'drId' => $this->levelingDokter['drId'],
            'drName' => $this->levelingDokter['drName'],
            'poliId' => $this->levelingDokter['poliId'],
            'poliDesc' => $this->levelingDokter['poliDesc'],
            'tglEntry' => $this->levelingDokter['tglEntry'],
            'levelDokter' => $this->levelingDokter['levelDokter'],
        ];

        $this->save('Tambah leveling dokter — ' . $this->levelingDokter['drName'] . ' (' . $this->levelingDokter['levelDokter'] . ')');
        $this->reset(['levelingDokter']);
        $this->levelingDokter['levelDokter'] = 'Utama';
    }

    public function removeLevelingDokter(string $tglEntry): void
    {
        $list = collect($this->pengkajianAwal['levelingDokter'] ?? []);
        $removed = $list->firstWhere('tglEntry', $tglEntry);
        $drName = $removed['drName'] ?? '-';
        $this->pengkajianAwal['levelingDokter'] = $list->where('tglEntry', '!=', $tglEntry)->values()->toArray();
        $this->save('Hapus leveling dokter — ' . $drName);
    }

    public function setLevelDokter(int $index, string $level): void
    {
        $list = &$this->pengkajianAwal['levelingDokter'];
        if (!isset($list[$index])) {
            $this->dispatch('toast', type: 'error', message: 'Data tidak ditemukan.');
            return;
        }
        if (($list[$index]['levelDokter'] ?? '') === $level) {
            $this->dispatch('toast', type: 'error', message: "Sudah berstatus {$level}.");
            return;
        }
        $list[$index]['levelDokter'] = $level;
        $this->save('Ubah leveling dokter — ' . ($list[$index]['drName'] ?? '-') . ' (' . $level . ')');
    }

    private function afterSave(string $msg): void
    {
        $this->incrementVersion('modal-pengkajian-awal-ri');
        $this->dispatch('refresh-after-ri.saved', tab: 'pengkajian-perawat');
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->reset(['levelingDokter']);
        $this->levelingDokter['levelDokter'] = 'Utama';
    }
};
?>

<div class="space-y-4" wire:key="{{ $this->renderKey('modal-pengkajian-awal-ri', [$riHdrNo ?? 'new']) }}"
    x-data="{
        sectionDirty: false,
        openedAt: 0,
        tab: 'pengkajian-perawat',
        markDirty() {
            if (!this.sectionDirty && Date.now() - this.openedAt > 300) {
                this.sectionDirty = true;
                this.$dispatch('section-dirty', { tab: this.tab });
            }
        },
    }" x-init="openedAt = Date.now();
    window.addEventListener('refresh-after-ri.saved', (e) => {
        // hanya bereaksi pada save tab sendiri — kalau tidak, save tab lain ikut
        // menghapus penanda dirty tab ini padahal isinya belum tersimpan
        const savedTab = e.detail?.tab;
        if (savedTab && savedTab !== 'pengkajian-perawat') return;
        sectionDirty = false;
        openedAt = Date.now();
        $dispatch('section-clean', { tab: tab });
    });" x-on:input="markDirty()" x-on:change="markDirty()">

    {{-- ── Read-only banner ── --}}
    @if ($isFormLocked)
        <div
            class="flex items-center gap-2 px-4 py-2.5 rounded-lg
                    bg-amber-50 border border-amber-200 text-amber-800
                    dark:bg-amber-900/20 dark:border-amber-700 dark:text-amber-300 text-sm">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
            Pasien sudah pulang — form dalam mode <strong>read-only</strong>.
        </div>
    @elseif ($isReadOnlyByRole)
        <div
            class="flex items-center gap-2 px-4 py-2.5 rounded-lg
                    bg-blue-50 border border-blue-200 text-blue-800
                    dark:bg-blue-900/20 dark:border-blue-700 dark:text-blue-300 text-sm">
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            Mode lihat (view-only) — hanya <strong>Perawat / Admin</strong> yang dapat mengedit & menyimpan Pengkajian
            Awal Perawat.
        </div>
    @endif

    {{-- ══════════════════════════════════════════
    | BAGIAN 1 — DATA UMUM
    ══════════════════════════════════════════ --}}
    <x-border-form title="Bagian 1 — Data Umum" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="true">
        {{-- 1 baris, grid 12 kolom: 4 dropdown sempit (2 kolom) + Diagnosis Masuk lebar (4 kolom). --}}
        <div class="mt-3 grid grid-cols-6 xl:grid-cols-12 gap-2 items-start">

            {{-- Kondisi Saat Masuk --}}
            <div class="col-span-3 xl:col-span-2">
                <x-input-label value="Kondisi Saat Masuk" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian1DataUmum.kondisiSaatMasuk"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::KONDISI_SAAT_MASUK as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
            </div>

            {{-- Diagnosis Masuk (paling lebar — teks bebas) --}}
            <div class="col-span-3 xl:col-span-4">
                <x-input-label value="Diagnosis Masuk" />
                <x-text-input wire:model.live="pengkajianAwal.bagian1DataUmum.diagnosaMasuk"
                    class="w-full mt-1" placeholder="Diagnosis masuk..." :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>

            {{-- Asal Pasien --}}
            <div class="col-span-2 xl:col-span-2">
                <x-input-label value="Asal Pasien" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian1DataUmum.asalPasien.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::ASAL_PASIEN as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (($pengkajianAwal['bagian1DataUmum']['asalPasien']['pilihan'] ?? '') === 'lainnya')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian1DataUmum.asalPasien.keterangan"
                        class="w-full mt-1" placeholder="Keterangan asal pasien..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

            {{-- DPJP: sengaja dihapus dari grid (dulu div kosong penahan kolom) — sudah tampil di header pasien. --}}

            {{-- Barang Berharga --}}
            <div class="col-span-2 xl:col-span-2">
                <x-input-label value="Barang Berharga" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian1DataUmum.barangBerharga.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::BARANG_BERHARGA as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (($pengkajianAwal['bagian1DataUmum']['barangBerharga']['pilihan'] ?? '') === 'ada')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian1DataUmum.barangBerharga.catatan"
                        class="w-full mt-1" placeholder="Catatan barang berharga..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

            {{-- Alat Bantu --}}
            <div class="col-span-2 xl:col-span-2">
                <x-input-label value="Alat Bantu" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian1DataUmum.alatBantu.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::ALAT_BANTU as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (($pengkajianAwal['bagian1DataUmum']['alatBantu']['pilihan'] ?? '') === 'lainnya')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian1DataUmum.alatBantu.keterangan"
                        class="w-full mt-1" placeholder="Keterangan alat bantu..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
                @if (!empty($pengkajianAwal['bagian1DataUmum']['alatBantu']['pilihan']))
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian1DataUmum.alatBantu.catatan"
                        class="w-full mt-1" placeholder="Catatan alat bantu..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════════
    | BAGIAN 2 — RIWAYAT PASIEN
    ══════════════════════════════════════════ --}}
    <x-border-form title="Bagian 2 — Riwayat Pasien" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="false">
        <div class="mt-3 space-y-4">

            {{-- Riwayat Penyakit / Operasi / Cedera --}}
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <x-input-label value="Riwayat Penyakit / Operasi / Cedera" />
                    <x-select-input
                        wire:model.live="pengkajianAwal.bagian2RiwayatPasien.riwayatPenyakitOperasiCedera.pilihan"
                        class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                        <option value="">— Pilih —</option>
                        @foreach (PengkajianAwalRiOptions::RIWAYAT_PENYAKIT as $nilaiOpsi => $labelOpsi)
                            <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                        @endforeach
                    </x-select-input>
                    @if (
                        ($pengkajianAwal['bagian2RiwayatPasien']['riwayatPenyakitOperasiCedera'][
                            'pilihan'
                        ] ??
                            '') ===
                            'lainnya')
                        <x-text-input
                            wire:model.live="pengkajianAwal.bagian2RiwayatPasien.riwayatPenyakitOperasiCedera.keterangan"
                            class="w-full mt-1" placeholder="Keterangan riwayat..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                    @endif
                </div>
                <div>
                    <x-input-label value="Deskripsi Riwayat" />
                    <x-textarea
                        wire:model.live="pengkajianAwal.bagian2RiwayatPasien.riwayatPenyakitOperasiCedera.deskripsi"
                        class="w-full mt-1" rows="3" placeholder="Deskripsi riwayat penyakit..."
                        :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
            </div>

            {{-- Kebiasaan: Merokok + Alkohol/Obat — 2 kartu sebaris --}}
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 items-start">

                {{-- Kebiasaan: Merokok --}}
                <div class="p-3 rounded-lg border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800">
                    <p class="text-sm font-semibold text-ink dark:text-white mb-2 uppercase tracking-wide">Kebiasaan
                        Merokok</p>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <x-input-label value="Status" />
                            <x-select-input
                                wire:model.live="pengkajianAwal.bagian2RiwayatPasien.kebiasaan.merokok.pilihan"
                                class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                                <option value="">— Pilih —</option>
                                @foreach (PengkajianAwalRiOptions::KEBIASAAN as $nilaiOpsi => $labelOpsi)
                                    <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                        @if (in_array(
                                $pengkajianAwal['bagian2RiwayatPasien']['kebiasaan']['merokok']['pilihan'] ?? '',
                                ['ya', 'berhenti']))
                            <div>
                                <x-input-label value="Jenis Rokok" />
                                <x-text-input
                                    wire:model.live="pengkajianAwal.bagian2RiwayatPasien.kebiasaan.merokok.detail.jenis"
                                    class="w-full mt-1" placeholder="Filter, Kretek, dll..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                            </div>
                            <div>
                                <x-input-label value="Jumlah/Hari (batang)" />
                                <x-text-input
                                    wire:model.live="pengkajianAwal.bagian2RiwayatPasien.kebiasaan.merokok.detail.jumlahPerHari"
                                    class="w-full mt-1" type="number" step="1" min="0"
                                    :disabled="$isFormLocked || $isReadOnlyByRole" />
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Kebiasaan: Alkohol/Obat --}}
                <div class="p-3 rounded-lg border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800">
                    <p class="text-sm font-semibold text-ink dark:text-white mb-2 uppercase tracking-wide">
                        Kebiasaan Alkohol / Obat-obatan</p>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <x-input-label value="Status" />
                            <x-select-input
                                wire:model.live="pengkajianAwal.bagian2RiwayatPasien.kebiasaan.alkoholObat.pilihan"
                                class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                                <option value="">— Pilih —</option>
                                @foreach (PengkajianAwalRiOptions::KEBIASAAN as $nilaiOpsi => $labelOpsi)
                                    <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                        @if (in_array(
                                $pengkajianAwal['bagian2RiwayatPasien']['kebiasaan']['alkoholObat']['pilihan'] ??
                                    '',
                                ['ya', 'berhenti']))
                            <div>
                                <x-input-label value="Jenis" />
                                <x-text-input
                                    wire:model.live="pengkajianAwal.bagian2RiwayatPasien.kebiasaan.alkoholObat.detail.jenis"
                                    class="w-full mt-1" placeholder="Jenis alkohol/obat..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                            </div>
                            <div>
                                <x-input-label value="Jumlah/Hari" />
                                <x-text-input
                                    wire:model.live="pengkajianAwal.bagian2RiwayatPasien.kebiasaan.alkoholObat.detail.jumlahPerHari"
                                    class="w-full mt-1" type="number" step="any" min="0"
                                    :disabled="$isFormLocked || $isReadOnlyByRole" />
                            </div>
                        @endif
                    </div>
                </div>

            </div>{{-- /kebiasaan 2 kartu --}}

            {{-- Vaksinasi + Riwayat Keluarga — satu baris (3 kolom) --}}
            <div class="grid grid-cols-1 md:grid-cols-3 gap-2 items-start">
                <div>
                    <x-input-label value="Vaksinasi Influenza" />
                    <x-select-input
                        wire:model.live="pengkajianAwal.bagian2RiwayatPasien.vaksinasi.influenza.pilihan"
                        class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                        <option value="">— Pilih —</option>
                        @foreach (PengkajianAwalRiOptions::VAKSINASI as $nilaiOpsi => $labelOpsi)
                            <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <div>
                    <x-input-label value="Vaksinasi Pneumonia" />
                    <x-select-input
                        wire:model.live="pengkajianAwal.bagian2RiwayatPasien.vaksinasi.pneumonia.pilihan"
                        class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                        <option value="">— Pilih —</option>
                        @foreach (PengkajianAwalRiOptions::VAKSINASI as $nilaiOpsi => $labelOpsi)
                            <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                        @endforeach
                    </x-select-input>
                </div>

                {{-- Riwayat Keluarga (keterangan menumpuk di bawahnya saat pilih "Lainnya") --}}
                <div>
                    <x-input-label value="Riwayat Penyakit Keluarga" />
                    <x-select-input
                        wire:model.live="pengkajianAwal.bagian2RiwayatPasien.riwayatKeluarga.pilihan"
                        class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                        <option value="">— Pilih —</option>
                        @foreach (PengkajianAwalRiOptions::RIWAYAT_KELUARGA as $nilaiOpsi => $labelOpsi)
                            <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                        @endforeach
                    </x-select-input>
                    @if (
                        ($pengkajianAwal['bagian2RiwayatPasien']['riwayatKeluarga']['pilihan'] ?? '') ===
                            'lainnya')
                        <x-text-input
                            wire:model.live="pengkajianAwal.bagian2RiwayatPasien.riwayatKeluarga.keterangan"
                            class="w-full mt-1" placeholder="Keterangan riwayat keluarga..."
                            :disabled="$isFormLocked || $isReadOnlyByRole" />
                    @endif
                </div>
            </div>

        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════════
    | BAGIAN 3 — PSIKOSOSIAL & EKONOMI
    ══════════════════════════════════════════ --}}
    <x-border-form title="Bagian 3 — Psikososial & Ekonomi" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">
        <div class="mt-3 grid grid-cols-6 gap-2">

            {{-- Agama / Kepercayaan --}}
            <div>
                <x-input-label value="Agama / Kepercayaan" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.agamaKepercayaan.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::AGAMA as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (
                    ($pengkajianAwal['bagian3PsikososialDanEkonomi']['agamaKepercayaan']['pilihan'] ??
                        '') ===
                        'lainnya')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.agamaKepercayaan.keterangan"
                        class="w-full mt-1" placeholder="Keterangan agama..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

            {{-- Status Pernikahan --}}
            <div>
                <x-input-label value="Status Pernikahan" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.statusPernikahan.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::STATUS_PERNIKAHAN as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
            </div>

            {{-- Tempat Tinggal --}}
            <div>
                <x-input-label value="Tempat Tinggal" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.tempatTinggal.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::TEMPAT_TINGGAL as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (
                    ($pengkajianAwal['bagian3PsikososialDanEkonomi']['tempatTinggal']['pilihan'] ??
                        '') ===
                        'lainnya')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.tempatTinggal.keterangan"
                        class="w-full mt-1" placeholder="Keterangan tempat tinggal..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

            {{-- Aktivitas --}}
            <div>
                <x-input-label value="Aktivitas" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.aktivitas.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::AKTIVITAS as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
            </div>

            {{-- Status Emosional --}}
            <div>
                <x-input-label value="Status Emosional" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.statusEmosional.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::STATUS_EMOSIONAL as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (
                    ($pengkajianAwal['bagian3PsikososialDanEkonomi']['statusEmosional']['pilihan'] ??
                        '') ===
                        'lainnya')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.statusEmosional.keterangan"
                        class="w-full mt-1" placeholder="Keterangan status emosional..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

            {{-- Informasi Didapat Dari --}}
            <div>
                <x-input-label value="Informasi Didapat Dari" />
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.informasiDidapatDari.pilihan"
                    class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Pilih —</option>
                    @foreach (PengkajianAwalRiOptions::INFORMASI_DARI as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                @if (
                    ($pengkajianAwal['bagian3PsikososialDanEkonomi']['informasiDidapatDari'][
                        'pilihan'
                    ] ??
                        '') ===
                        'lainnya')
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.informasiDidapatDari.keterangan"
                        class="w-full mt-1" placeholder="Keterangan sumber informasi..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                @endif
            </div>

        </div>

        {{-- Nilai Kebudayaan yang Dipercaya — toggle ya/tidak (standar tidak), keterangan muncul bila ya (pola riwayat alergi) --}}
        <div class="flex flex-col gap-2 mt-4 sm:flex-row sm:items-center">
            <div class="shrink-0 sm:w-80">
                <x-toggle
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.nilaiKebudayaan.pilihan"
                    trueValue="ya" falseValue="tidak" label="Ada nilai kebudayaan yang dipercaya"
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
            @if (($pengkajianAwal['bagian3PsikososialDanEkonomi']['nilaiKebudayaan']['pilihan'] ?? 'tidak') === 'ya')
                <x-text-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.nilaiKebudayaan.keterangan"
                    class="w-full" placeholder="Keterangan nilai kebudayaan (mis. pantangan makanan, ritual, pengobatan tradisional)..."
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
            @endif
        </div>

        {{-- Identifikasi Hambatan — toggle ya/tidak (standar tidak); bila ya, jenis & keterangan muncul (pola Nilai Kebudayaan) --}}
        <div class="flex flex-col gap-2 mt-4 sm:flex-row sm:items-center">
            <div class="shrink-0 sm:w-80">
                <x-toggle
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.identifikasiHambatan.pilihan"
                    trueValue="ya" falseValue="tidak" label="Ada hambatan komunikasi / edukasi"
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
            @if (($pengkajianAwal['bagian3PsikososialDanEkonomi']['identifikasiHambatan']['pilihan'] ?? 'tidak') === 'ya')
                <x-select-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.identifikasiHambatan.jenis"
                    class="w-full sm:w-64 sm:shrink-0" :disabled="$isFormLocked || $isReadOnlyByRole">
                    <option value="">— Jenis Hambatan —</option>
                    @foreach (PengkajianAwalRiOptions::HAMBATAN as $nilaiOpsi => $labelOpsi)
                        <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                    @endforeach
                </x-select-input>
                <x-text-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.identifikasiHambatan.keterangan"
                    class="w-full" placeholder="Keterangan hambatan (mis. hanya bisa bahasa Jawa, gangguan pendengaran berat)..."
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
            @endif
        </div>

        {{-- Tindak Lanjut Hambatan — teks bebas, hanya muncul bila ada hambatan --}}
        @if (($pengkajianAwal['bagian3PsikososialDanEkonomi']['identifikasiHambatan']['pilihan'] ?? 'tidak') === 'ya')
            <div class="mt-2 sm:pl-80">
                <x-text-input
                    wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.identifikasiHambatan.tindakLanjut"
                    class="w-full" placeholder="Tindak lanjut hambatan (mis. dampingi penerjemah keluarga, edukasi tertulis, libatkan alat bantu dengar)..."
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>
        @endif

        {{-- Keluarga Dekat --}}
        <div class="mt-4 p-3 rounded-lg border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800">
            <p class="text-sm font-semibold text-ink dark:text-white mb-2 uppercase tracking-wide">Keluarga
                Dekat yang Dapat Dihubungi</p>
            <div class="grid grid-cols-3 gap-3">
                <div>
                    <x-input-label value="Nama" />
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.keluargaDekat.nama"
                        class="w-full mt-1" placeholder="Nama keluarga..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
                <div>
                    <x-input-label value="Hubungan" />
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.keluargaDekat.hubungan"
                        class="w-full mt-1" placeholder="Ayah, Ibu, Suami, dll..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
                <div>
                    <x-input-label value="No. Telepon" />
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian3PsikososialDanEkonomi.keluargaDekat.telp"
                        class="w-full mt-1" placeholder="08xxxxxxxxxx" :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
            </div>
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════════
    | BAGIAN 4 — TTV & PEMERIKSAAN FISIK
    ══════════════════════════════════════════ --}}
    <x-border-form title="Bagian 4 — Tanda Vital & Pemeriksaan Fisik" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">

        {{-- TTV --}}
        <div class="mt-3 grid grid-cols-9 gap-2">
            @foreach ([['key' => 'sistolik', 'label' => 'Sistolik (mmHg)'], ['key' => 'distolik', 'label' => 'Diastolik (mmHg)'], ['key' => 'frekuensiNadi', 'label' => 'Nadi (x/mnt)'], ['key' => 'frekuensiNafas', 'label' => 'Nafas (x/mnt)'], ['key' => 'suhu', 'label' => 'Suhu (°C)'], ['key' => 'spo2', 'label' => 'SPO2 (%)'], ['key' => 'gda', 'label' => 'GDA (mg/dL)'], ['key' => 'bb', 'label' => 'BB (Kg)'], ['key' => 'tb', 'label' => 'TB (Cm)']] as $ttv)
                <div>
                    <x-input-label value="{{ $ttv['label'] }}" />
                    <x-text-input
                        wire:model.live="pengkajianAwal.bagian4PemeriksaanFisik.tandaVital.{{ $ttv['key'] }}"
                        class="w-full mt-1" type="number" step="any" :disabled="$isFormLocked || $isReadOnlyByRole" />
                </div>
            @endforeach
        </div>

        {{-- Keluhan Utama --}}
        <div class="mt-3">
            <x-input-label value="Keluhan Utama" />
            <x-textarea
                wire:model.live="pengkajianAwal.bagian4PemeriksaanFisik.keluhanUtama"
                class="w-full mt-1" rows="2" placeholder="Keluhan utama pasien..." :disabled="$isFormLocked || $isReadOnlyByRole" />
        </div>

        {{-- Pemeriksaan Sistem Organ --}}
        <div class="mt-4">
            <p class="text-sm font-semibold text-ink dark:text-white mb-3 uppercase tracking-wide">Pemeriksaan
                Sistem Organ</p>

            @php
                $organSystems = collect(PengkajianAwalRiOptions::SISTEM_ORGAN)
                    ->map(fn($organ, $path) => ['path' => $path, 'label' => $organ['label'], 'opts' => $organ['opsi']])
                    ->values()
                    ->all();
            @endphp

            {{-- 4 kolom: baris 1 = 4 sistem organ, baris 2 = 2 sisanya + Neurologi (col-span-2) --}}
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-2 items-start">
                @foreach ($organSystems as $organ)
                    @php
                        $currentPilihan =
                            $pengkajianAwal['bagian4PemeriksaanFisik'][
                                'pemeriksaanSistemOrgan'
                            ][$organ['path']]['pilihan'] ?? '';
                    @endphp
                    <div class="p-3 rounded-lg border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800">
                        {{-- pakai :value (bound), BUKAN value="{{ }}" — "{{ }}" meng-escape & jadi &amp;
                             lalu komponen meng-escape lagi → tampil "&amp;" di layar --}}
                        <x-input-label :value="$organ['label']" />
                        <x-select-input
                            wire:model.live="pengkajianAwal.bagian4PemeriksaanFisik.pemeriksaanSistemOrgan.{{ $organ['path'] }}.pilihan"
                            class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                            <option value="">— Pilih —</option>
                            @foreach ($organ['opts'] as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </x-select-input>
                        @if ($currentPilihan === 'lainnya')
                            <x-text-input
                                wire:model.live="pengkajianAwal.bagian4PemeriksaanFisik.pemeriksaanSistemOrgan.{{ $organ['path'] }}.keterangan"
                                class="w-full mt-1" placeholder="Keterangan..." :disabled="$isFormLocked || $isReadOnlyByRole" />
                        @endif
                    </div>
                @endforeach

                {{-- Neurologi (special — punya GCS) --}}
                @php
                    $neuroKesadaran =
                        $pengkajianAwal['bagian4PemeriksaanFisik'][
                            'pemeriksaanSistemOrgan'
                        ]['neurologi']['tingkatKesadaran']['pilihan'] ?? '';
                @endphp
                <div
                    class="p-3 rounded-lg border border-hairline dark:border-gray-700 bg-canvas dark:bg-gray-800 col-span-2">
                    <p class="text-sm font-semibold text-ink dark:text-white mb-2 uppercase tracking-wide">Neurologi</p>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <x-input-label value="Tingkat Kesadaran" />
                            <x-select-input
                                wire:model.live="pengkajianAwal.bagian4PemeriksaanFisik.pemeriksaanSistemOrgan.neurologi.tingkatKesadaran.pilihan"
                                class="w-full mt-1" :disabled="$isFormLocked || $isReadOnlyByRole">
                                <option value="">— Pilih —</option>
                                @foreach (PengkajianAwalRiOptions::TINGKAT_KESADARAN as $nilaiOpsi => $labelOpsi)
                                    <option value="{{ $nilaiOpsi }}">{{ $labelOpsi }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                        <div>
                            <x-input-label value="GCS (E/V/M)" />
                            <x-text-input
                                wire:model.live="pengkajianAwal.bagian4PemeriksaanFisik.pemeriksaanSistemOrgan.neurologi.gcs"
                                class="w-full mt-1" placeholder="Contoh: E4V5M6" :disabled="$isFormLocked || $isReadOnlyByRole" />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </x-border-form>

    {{-- ══════════════════════════════════════════
    | LEVELING DOKTER
    ══════════════════════════════════════════ --}}
    <x-border-form title="Leveling Dokter (DPJP)" align="start" bgcolor="bg-surface-soft" :collapsible="true"
        :open="false">

        {{-- Tabel Leveling Dokter --}}
        @php $levelingList = $pengkajianAwal['levelingDokter'] ?? []; @endphp

        @if (count($levelingList) > 0)
            <div class="mt-3 overflow-x-auto rounded-2xl border border-hairline bg-canvas dark:border-gray-700 dark:bg-gray-900">
                <table class="min-w-full text-sm">
                    <thead class="bg-surface-card dark:bg-gray-800">
                        <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Dokter</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Poli</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Level</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Tgl Entry</th>
                            @if (!$isFormLocked && !$isReadOnlyByRole)
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700 text-center">Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($levelingList as $idx => $dr)
                            <tr class="border-b border-hairline dark:border-gray-700 hover:bg-surface-soft dark:hover:bg-gray-800/60">
                                <td class="px-4 py-3 font-medium text-ink dark:text-gray-100">
                                    {{ $dr['drName'] ?? '-' }}</td>
                                <td class="px-4 py-3 text-muted dark:text-gray-400">{{ $dr['poliDesc'] ?? '-' }}
                                </td>
                                <td class="px-4 py-3">
                                    @if (($dr['levelDokter'] ?? '') === 'Utama')
                                        <span
                                            class="px-2 py-0.5 rounded-full bg-brand/10 text-brand font-semibold text-sm">Utama</span>
                                    @else
                                        <span
                                            class="px-2 py-0.5 rounded-full bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300 font-semibold text-sm">Rawat
                                            Gabung</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 font-mono text-muted">{{ $dr['tglEntry'] ?? '-' }}</td>
                                @if (!$isFormLocked && !$isReadOnlyByRole)
                                    <td class="px-4 py-3 text-center">
                                        <div class="flex items-center justify-center gap-1">
                                            @if (($dr['levelDokter'] ?? '') !== 'Utama')
                                                <x-ghost-button type="button" class="!text-sm !py-0.5 !px-2"
                                                    wire:click="setLevelDokter({{ $idx }}, 'Utama')">
                                                    Utama
                                                </x-ghost-button>
                                            @endif
                                            @if (($dr['levelDokter'] ?? '') !== 'RawatGabung')
                                                <x-ghost-button type="button" class="!text-sm !py-0.5 !px-2"
                                                    wire:click="setLevelDokter({{ $idx }}, 'RawatGabung')">
                                                    Rawat Gabung
                                                </x-ghost-button>
                                            @endif
                                            {{-- Tombol sampah baris tabel = standar x-outline-button merah-tint
                                                 (lihat docs/standar-komponen-tombol.md, contoh e-resep) --}}
                                            <x-hapus-button wire:click.prevent="removeLevelingDokter('{{ $dr['tglEntry'] }}')" confirm="Hapus dokter ini dari daftar?" title="Hapus dokter dari daftar leveling" />
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="mt-3 text-sm text-muted-soft italic">Belum ada dokter dalam daftar leveling.</p>
        @endif

        {{-- Form Tambah Leveling Dokter --}}
        @if (!$isFormLocked && !$isReadOnlyByRole)
            <div
                class="mt-4 p-3 rounded-lg border border-dashed border-gray-300 dark:border-gray-600 bg-canvas dark:bg-gray-800/50">
                <p class="text-sm font-semibold text-ink dark:text-white mb-3 uppercase tracking-wide">Tambah
                    Dokter</p>
                <div class="grid grid-cols-5 gap-3 items-end">

                    {{-- LOV Dokter --}}
                    <div class="col-span-2">
                        <livewire:lov.dokter.lov-dokter target="leveling-dokter-ri" label="Cari Dokter"
                            placeholder="Ketik nama/kode dokter..." :initialDrId="$levelingDokter['drId'] ?? null"
                            wire:key="lov-dokter-leveling-ri-{{ $riHdrNo }}" />
                        <x-input-error :messages="$errors->get('levelingDokter.drId')" class="mt-1" />

                        {{-- Preview dokter terpilih --}}
                        @if (!empty($levelingDokter['drName']))
                            <p class="mt-1 text-sm text-muted dark:text-gray-400">
                                Poli: <span
                                    class="font-medium text-body dark:text-gray-300">{{ $levelingDokter['poliDesc'] ?? '-' }}</span>
                            </p>
                        @endif
                    </div>

                    {{-- Level Dokter --}}
                    <div class="col-span-2">
                        <x-input-label value="Level Dokter" />
                        <x-select-input wire:model.live="levelingDokter.levelDokter" class="w-full mt-1">
                            <option value="Utama">Utama</option>
                            <option value="RawatGabung">Rawat Gabung</option>
                        </x-select-input>
                        <x-input-error :messages="$errors->get('levelingDokter.levelDokter')" class="mt-1" />
                    </div>

                    {{-- Tombol Tambah --}}
                    <div class="col-span-1">
                        <x-primary-button type="button" wire:click="addLevelingDokter" :disabled="empty($levelingDokter['drId'])">
                            <x-ikon nama="tambah" class="mr-1" />
                            Tambah Dokter
                        </x-primary-button>
                    </div>

                </div>
            </div>
        @endif
    </x-border-form>

    {{-- ══════════════════════════════════════════
    | BAGIAN 5 — CATATAN & TTD
    ══════════════════════════════════════════ --}}
    <x-border-form title="Bagian 5 — Catatan & Tanda Tangan" align="start" bgcolor="bg-surface-soft"
        :collapsible="true" :open="false">

        {{-- Catatan Umum + Rumusan Masalah + Diagnosa Keperawatan — sebaris --}}
        <div class="mt-3 grid grid-cols-1 md:grid-cols-3 gap-3 items-start">

            {{-- Catatan Umum --}}
            <div>
                <x-input-label value="Catatan Umum" />
                <x-textarea
                    wire:model.live="pengkajianAwal.bagian5CatatanDanTandaTangan.catatanUmum"
                    class="w-full mt-1" rows="2" placeholder="Catatan tambahan..." :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>

            {{-- Rumusan Masalah --}}
            <div>
                <x-input-label value="Rumusan Masalah" />
                <x-textarea
                    wire:model.live="pengkajianAwal.bagian5CatatanDanTandaTangan.rumusanMasalah"
                    class="w-full mt-1" rows="2"
                    placeholder="Masalah keperawatan, mis: Nyeri akut b.d agen pencedera fisiologis..."
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
                <p class="mt-1 text-sm italic text-muted dark:text-gray-400">
                    Tindak lanjuti rumusan masalah ini dengan mengisi <span class="font-semibold">Asuhan
                        Keperawatan</span> (diagnosis SDKI + intervensi SIKI + luaran SLKI).
                </p>
            </div>

            {{-- Diagnosa Keperawatan — tulisan perawat sendiri, sejajar dengan Rumusan Masalah --}}
            <div>
                <x-input-label value="Diagnosa Keperawatan" />
                <x-textarea
                    wire:model.live="pengkajianAwal.bagian5CatatanDanTandaTangan.diagnosaKeperawatan"
                    class="w-full mt-1" rows="2"
                    placeholder="Diagnosa keperawatan, mis: Nyeri akut, Risiko jatuh, Defisit nutrisi..."
                    :disabled="$isFormLocked || $isReadOnlyByRole" />
            </div>

        </div>{{-- /catatan + rumusan masalah + diagnosa keperawatan --}}

        {{-- TTD Perawat --}}
        <div class="mt-3">
            <x-signature.ttd-petugas :framed="false" :allowClear="false" :ttd="$pengkajianAwal['bagian5CatatanDanTandaTangan'][
                'petugasPengkaji'
            ] ?? ''" :date="$pengkajianAwal['bagian5CatatanDanTandaTangan']['jamPengkaji'] ??
                ''"
                :code="$pengkajianAwal['bagian5CatatanDanTandaTangan'][
                    'petugasPengkajiCode'
                ] ?? ''" :locked="$isFormLocked || $isReadOnlyByRole" :canSign="auth()
                    ->user()
                    ?->hasAnyRole(['Perawat', 'Admin'])" sign="setPetugasPengkaji"
                nameLabel="Petugas Pengkaji" dateLabel="Jam Pengkajian" signLabel="TTD Saya" />

            @if (!$isFormLocked && filled($pengkajianAwal['bagian5CatatanDanTandaTangan']['petugasPengkaji'] ?? ''))
                @can('ri.dokumen.bukaKunci')
                    <div class="pt-2">
                        <x-confirm-button variant="warning-soft" action="bukaKunciTtd()" title="Buka Kunci TTD"
                            message="TTD petugas pengkaji akan dicabut dan harus ditandatangani ulang. Lanjutkan?"
                            confirmText="Ya, Buka Kunci" class="gap-1.5 whitespace-nowrap">
                            <x-ikon nama="buka-kunci" />
                            Buka Kunci TTD
                        </x-confirm-button>
                    </div>
                @endcan
            @endif
        </div>
    </x-border-form>


</div>

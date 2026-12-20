<?php
// resources/views/pages/transaksi/ugd/emr-ugd/asuhan-keperawatan/rm-asuhan-keperawatan-ugd-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Carbon\Carbon;
use Livewire\Attributes\On;
use App\Services\SatuSehat\AntreanSatuSehat;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?int $rjNo = null;
    /** IRISAN dokumen: hanya cabang `asuhanKeperawatan`. */
    public array $daftarAskep = [];

    public array $formEntryAsuhanKeperawatan = [
        'tglAsuhanKeperawatan' => '',
        'petugasAsuhanKeperawatan' => '',
        'petugasAsuhanKeperawatanCode' => '',
        'diagKepId' => '',
        'diagKepDesc' => '',
        'diagKepJson' => [],
        'perumusanDiagnosis' => [
            'penyebabDipilih' => [],
            'faktorResikoDipilih' => [],
            'tandaMayorSubjDipilih' => [],
            'tandaMayorObjDipilih' => [],
            'tandaMinorSubjDipilih' => [],
            'tandaMinorObjDipilih' => [],
            'kondisiKlinisDipilih' => [],
            'rumusanDiagnosis' => '',
        ],
        'perencanaanLuaran' => [
            'kriteriaHasilDipilih' => [],
        ],
        'perencanaanIntervensi' => [
            'tindakanDipilih' => [],
        ],
    ];

    public array $renderVersions = [];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarAskep = $data['asuhanKeperawatan'] ?? [];
    }
    protected array $renderAreas = ['modal-asuhan-keperawatan-ugd'];

    /**
     * rjNo datang lewat PROP dari induk (anak lahir di dalam @if($rjNo)), bukan lagi
     * lewat event open-rm-*: satu kali baca CLOB, tidak ada race urutan event.
     * Handler #[On] tetap dipertahankan untuk reloadEvent tab & pemanggil lain.
     */
    public function mount(?int $rjNo = null): void
    {
        $this->registerAreas(['modal-asuhan-keperawatan-ugd']);

        if (filled($rjNo)) {
            $this->open($rjNo);
        }
    }

    /*
     | ── FORMULIR DI MODAL ──
     | Riwayat beserta aksinya (hapus, salin, dst.) ada di kartu tab EMR; modal penuh HANYA formulir.
     | Tombol kartu langsung membuka formulir kosong; Simpan = modal ditutup, entri baru tampil di kartu.
     */
    /** Isi modal baru dirender sesudah dibuka, supaya membuka EMR tetap ringan. */
    public bool $modalTerbuka = false;

    public function namaModal(): string
    {
        return 'asuhan-keperawatan-ugd-' . ($this->rjNo ?? 'init');
    }

    /** Dipanggil tombol kartu Penilaian saat tab Diagnosa Keperawatan dibuka. */
    #[On('isi-asuhan-keperawatan-ugd')]
    public function openModal(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        // Dibaca ulang dari DB: petugas lain bisa saja sudah menambah entri / EMR baru saja terkunci.
        $this->open($this->rjNo);
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'EMR terkunci — data tidak dapat diubah.');
            return;
        }
        $this->kosongkanFormulir();
        $this->bukaFormulir();
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, edit, atau salinan). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: $this->namaModal());
    }

    /** Dipanggil sesudah simpan, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->kosongkanFormulir();
        $this->dispatch('close-modal', name: $this->namaModal());
    }

    private function kosongkanFormulir(): void
    {
        $this->resetFormEntry();
        $this->incrementVersion('modal-asuhan-keperawatan-ugd');
        $this->dispatch('asuhan-keperawatan-ugd-bersih');
    }

    #[On('open-rm-asuhan-keperawatan-ugd')]
    public function open(int $rjNo): void
    {
        if (empty($rjNo)) {
            return;
        }
        $this->rjNo = $rjNo;
        $this->resetFormEntry();
        $data = $this->findDataUGD($rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return;
        }
        $this->muatDariDokumen($data);
        $this->daftarAskep ??= [];
        $this->incrementVersion('modal-asuhan-keperawatan-ugd');
        // Kunci klinis mengikuti kebijakan trait (sengaja longgar), bukan inline ri_status.
        $this->isFormLocked = $this->checkEmrUGDStatus($rjNo);
    }

    #[On('lov.selected.ugdFormAsuhanKeperawatan')]
    public function onDiagKepSelected(string $target, ?array $payload): void
    {
        if (empty($payload)) {
            $this->formEntryAsuhanKeperawatan['diagKepId'] = '';
            $this->formEntryAsuhanKeperawatan['diagKepDesc'] = '';
            $this->formEntryAsuhanKeperawatan['diagKepJson'] = [];
            $this->resetPerumusan();
            return;
        }
        $this->formEntryAsuhanKeperawatan['diagKepId'] = $payload['diagkep_id'] ?? '';
        $this->formEntryAsuhanKeperawatan['diagKepDesc'] = $payload['diagkep_desc'] ?? '';
        $this->formEntryAsuhanKeperawatan['diagKepJson'] = $payload['diagkep_json'] ?? [];
        $this->resetPerumusan();
    }

    public function setTglAsuhanKeperawatan(): void
    {
        $this->formEntryAsuhanKeperawatan['tglAsuhanKeperawatan'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ── Toggle helpers ── */
    public function togglePerumusan(string $field, string $value): void
    {
        $arr = $this->formEntryAsuhanKeperawatan['perumusanDiagnosis'][$field] ?? [];
        if (in_array($value, $arr, true)) {
            $arr = array_values(array_filter($arr, fn($v) => $v !== $value));
        } else {
            $arr[] = $value;
        }
        $this->formEntryAsuhanKeperawatan['perumusanDiagnosis'][$field] = $arr;
        $this->buildRumusanDiagnosis();
    }

    public function toggleKriteriaHasil(string $value): void
    {
        $arr = $this->formEntryAsuhanKeperawatan['perencanaanLuaran']['kriteriaHasilDipilih'] ?? [];
        if (in_array($value, $arr, true)) {
            $arr = array_values(array_filter($arr, fn($v) => $v !== $value));
        } else {
            $arr[] = $value;
        }
        $this->formEntryAsuhanKeperawatan['perencanaanLuaran']['kriteriaHasilDipilih'] = $arr;
    }

    public function toggleTindakan(string $value): void
    {
        $arr = $this->formEntryAsuhanKeperawatan['perencanaanIntervensi']['tindakanDipilih'] ?? [];
        if (in_array($value, $arr, true)) {
            $arr = array_values(array_filter($arr, fn($v) => $v !== $value));
        } else {
            $arr[] = $value;
        }
        $this->formEntryAsuhanKeperawatan['perencanaanIntervensi']['tindakanDipilih'] = $arr;
    }

    protected function buildRumusanDiagnosis(): void
    {
        $form = $this->formEntryAsuhanKeperawatan;
        $p = $form['perumusanDiagnosis'];
        $desc = $form['diagKepDesc'];
        $sdki = $form['diagKepJson']['sdki'] ?? [];

        $isRisiko = !empty($sdki['faktor_risiko']);
        $hasPenyebab = !empty($sdki['penyebab']);

        $parts = [$desc];

        if ($isRisiko) {
            $fr = $p['faktorResikoDipilih'] ?? [];
            if (!empty($fr)) {
                $parts[] = 'dibuktikan dengan ' . implode('; ', $fr);
            }
        } elseif ($hasPenyebab) {
            $penyebab = $p['penyebabDipilih'] ?? [];
            if (!empty($penyebab)) {
                $parts[] = 'berhubungan dengan ' . implode('; ', $penyebab);
            }
            $tandaGejala = array_merge($p['tandaMayorSubjDipilih'] ?? [], $p['tandaMayorObjDipilih'] ?? [], $p['tandaMinorSubjDipilih'] ?? [], $p['tandaMinorObjDipilih'] ?? []);
            if (!empty($tandaGejala)) {
                $parts[] = 'dibuktikan dengan ' . implode('; ', $tandaGejala);
            }
        } else {
            $tandaGejala = array_merge($p['tandaMayorSubjDipilih'] ?? [], $p['tandaMayorObjDipilih'] ?? []);
            if (!empty($tandaGejala)) {
                $parts[] = 'dibuktikan dengan ' . implode('; ', $tandaGejala);
            }
        }

        $this->formEntryAsuhanKeperawatan['perumusanDiagnosis']['rumusanDiagnosis'] = implode(' ', $parts);
    }

    protected function rules(): array
    {
        return [
            'formEntryAsuhanKeperawatan.tglAsuhanKeperawatan' => 'required|date_format:d/m/Y H:i:s',
            'formEntryAsuhanKeperawatan.diagKepId' => 'required|string|exists:rsmst_diagkeperawatans,diagkep_id',
            'formEntryAsuhanKeperawatan.perumusanDiagnosis.rumusanDiagnosis' => 'required|string|min:5',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryAsuhanKeperawatan.tglAsuhanKeperawatan.required' => ':attribute wajib diisi.',
            'formEntryAsuhanKeperawatan.tglAsuhanKeperawatan.date_format' => 'Format :attribute harus dd/mm/yyyy hh:mm:ss.',
            'formEntryAsuhanKeperawatan.diagKepId.required' => ':attribute wajib dipilih.',
            'formEntryAsuhanKeperawatan.diagKepId.exists' => ':attribute tidak ditemukan.',
            'formEntryAsuhanKeperawatan.perumusanDiagnosis.rumusanDiagnosis.required' => 'Pilih minimal satu penyebab/faktor risiko atau tanda gejala.',
            'formEntryAsuhanKeperawatan.perumusanDiagnosis.rumusanDiagnosis.min' => ':attribute minimal :min karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryAsuhanKeperawatan.tglAsuhanKeperawatan' => 'Tanggal',
            'formEntryAsuhanKeperawatan.diagKepId' => 'Diagnosis Keperawatan',
            'formEntryAsuhanKeperawatan.perumusanDiagnosis.rumusanDiagnosis' => 'Rumusan diagnosis',
        ];
    }

    #[On('save-rm-asuhan-keperawatan-ugd')]
    public function addAsuhanKeperawatan(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return;
        }

        $this->formEntryAsuhanKeperawatan['petugasAsuhanKeperawatan'] = auth()->user()->myuser_name;
        $this->formEntryAsuhanKeperawatan['petugasAsuhanKeperawatanCode'] = auth()->user()->myuser_code;
        $this->buildRumusanDiagnosis();

        $this->validateWithToast();

        try {
            $this->withUgdLock(function () {
                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                $fresh['asuhanKeperawatan'] ??= [];
                $fresh['asuhanKeperawatan'][] = $this->formEntryAsuhanKeperawatan;
                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah Asuhan Keperawatan — entri ' . ($this->formEntryAsuhanKeperawatan['tglAsuhanKeperawatan'] ?: '-') . ' (' . ($this->formEntryAsuhanKeperawatan['diagKepId'] ?: '-') . ')', 'MR');
            });
            $this->closeModal(); // riwayat terbaru langsung terlihat di kartu tab EMR
            $this->afterSave('Asuhan Keperawatan berhasil ditambahkan.');
        } catch (LockTimeoutException) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sibuk, coba lagi.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function removeAsuhanKeperawatan(int $index): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang, form terkunci.');
            return;
        }
        try {
            $this->withUgdLock(function () use ($index) {
                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                if (!isset($fresh['asuhanKeperawatan'][$index])) {
                    throw new \RuntimeException('Data tidak ditemukan.');
                }
                $askepRow = $fresh['asuhanKeperawatan'][$index];
                array_splice($fresh['asuhanKeperawatan'], $index, 1);
                $fresh['asuhanKeperawatan'] = array_values($fresh['asuhanKeperawatan']);
                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Asuhan Keperawatan — entri ' . ($askepRow['tglAsuhanKeperawatan'] ?? '-') . ' (' . ($askepRow['diagKepId'] ?? '-') . ')', 'MR');
            });
            $this->afterSave('Asuhan Keperawatan berhasil dihapus.');
        } catch (LockTimeoutException) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sibuk, coba lagi.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ── IMPLEMENTASI (tindakan SIKI + skor SLKI, disimpan di dalam askep) ── */

    public array $formImpl = [
        'tglImpl' => '',
        'tindakanDilakukan' => [],
        'skorEvaluasi' => [],
    ];

    public ?int $activeImplIndex = null; // index askep yang sedang dibuka form implementasinya

    public function openFormImpl(int $askepIndex): void
    {
        $this->activeImplIndex = $askepIndex;
        $this->reset(['formImpl']);

        $this->incrementVersion('modal-asuhan-keperawatan-ugd');
    }

    public function closeFormImpl(): void
    {
        $this->activeImplIndex = null;
        $this->reset(['formImpl']);
        $this->incrementVersion('modal-asuhan-keperawatan-ugd');
    }

    public function setTglImpl(): void
    {
        $this->formImpl['tglImpl'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    public function toggleTindakanImpl(string $value): void
    {
        $arr = $this->formImpl['tindakanDilakukan'] ?? [];
        if (in_array($value, $arr, true)) {
            $arr = array_values(array_filter($arr, fn($v) => $v !== $value));
        } else {
            $arr[] = $value;
        }
        $this->formImpl['tindakanDilakukan'] = $arr;
    }

    public function addImplementasi(): void
    {
        if ($this->isFormLocked || $this->activeImplIndex === null) {
            return;
        }

        $this->validateWithToast(
            [
                'formImpl.tglImpl' => 'required|date_format:d/m/Y H:i:s',
            ],
            [
                'formImpl.tglImpl.required' => ':attribute wajib diisi.',
                'formImpl.tglImpl.date_format' => 'Format :attribute harus dd/mm/yyyy hh:mm:ss.',
            ],
            [
                'formImpl.tglImpl' => 'Tanggal',
            ],
        );

        try {
            $idx = $this->activeImplIndex;
            $this->withUgdLock(function () use ($idx) {
                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                if (!isset($fresh['asuhanKeperawatan'][$idx])) {
                    throw new \RuntimeException('Asuhan Keperawatan tidak ditemukan.');
                }

                $implEntry = array_merge($this->formImpl, [
                    'petugasImpl' => auth()->user()->myuser_name,
                    'petugasImplCode' => auth()->user()->myuser_code,
                ]);

                // Simpan di dalam askep. TANPA sinkron ke CPPT: UGD memang tak punya
                // CPPT/SOAP — implementasinya berhenti di sini, tidak dilempar ke
                // timeline profesi lain seperti di RI.
                $askep = $fresh['asuhanKeperawatan'][$idx];
                $fresh['asuhanKeperawatan'][$idx]['implementasi'] ??= [];
                $fresh['asuhanKeperawatan'][$idx]['implementasi'][] = $implEntry;

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Tambah Implementasi Askep — entri ' . ($implEntry['tglImpl'] ?: '-') . ' (' . ($askep['diagKepId'] ?? '-') . ')', 'MR');
            });
            $this->reset(['formImpl']);
            $this->activeImplIndex = null;
            $this->afterSave('Implementasi & evaluasi berhasil ditambahkan.');
        } catch (LockTimeoutException) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sibuk, coba lagi.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function removeImplementasi(int $askepIndex, int $implIndex): void
    {
        if ($this->isFormLocked) {
            return;
        }
        try {
            $this->withUgdLock(function () use ($askepIndex, $implIndex) {
                $fresh = $this->findDataUGD($this->rjNo) ?? [];
                if (!isset($fresh['asuhanKeperawatan'][$askepIndex]['implementasi'][$implIndex])) {
                    throw new \RuntimeException('Data tidak ditemukan.');
                }

                array_splice($fresh['asuhanKeperawatan'][$askepIndex]['implementasi'], $implIndex, 1);
                $fresh['asuhanKeperawatan'][$askepIndex]['implementasi'] = array_values($fresh['asuhanKeperawatan'][$askepIndex]['implementasi']);

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Implementasi Askep — entri ' . ($impl['tglImpl'] ?? '-') . ' oleh ' . ($impl['petugasImpl'] ?? '-'), 'MR');
            });
            $this->afterSave('Implementasi berhasil dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function resetFormEntry(): void
    {
        $this->reset(['formEntryAsuhanKeperawatan']);
        $this->resetValidation();
        $this->dispatch('lov-asuhan-keperawatan.reset', target: 'ugdFormAsuhanKeperawatan');
    }

    protected function resetPerumusan(): void
    {
        $this->formEntryAsuhanKeperawatan['perumusanDiagnosis'] = [
            'penyebabDipilih' => [],
            'faktorResikoDipilih' => [],
            'tandaMayorSubjDipilih' => [],
            'tandaMayorObjDipilih' => [],
            'tandaMinorSubjDipilih' => [],
            'tandaMinorObjDipilih' => [],
            'rumusanDiagnosis' => '',
        ];
        $this->formEntryAsuhanKeperawatan['perencanaanLuaran'] = ['kriteriaHasilDipilih' => []];
        $this->formEntryAsuhanKeperawatan['perencanaanIntervensi'] = ['tindakanDipilih' => []];
    }

    private function afterSave(string $msg): void
    {
        $this->incrementVersion('modal-asuhan-keperawatan-ugd');
        $this->dispatch('refresh-after-ugd.saved', tab: 'asuhan');
        $this->dispatch('toast', type: 'success', message: $msg);

        // SATUSEHAT: tiap simpan/hapus entri atau implementasi oleh perawat → langkah asuhan-keperawatan ke antrean
        // (Goal + CarePlan; entri baru dikirim, berubah di-PUT, dihapus dibatalkan). Jeda 120 dtk: isian beruntun
        // terkumpul jadi satu kiriman. Hanya bila Encounter sudah terkirim.
        $encounterSatuSehatAda = !empty(($this->findDataUGD($this->rjNo) ?? [])['satusehat']['encounterId'] ?? null);
        if ($encounterSatuSehatAda && !AntreanSatuSehat::jadwalkanKirimUgd((string) $this->rjNo, 'asuhan-keperawatan', 120)) {
            $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tidak terjangkau — kirim Asuhan Keperawatan lewat menu Kirim Satu Sehat.');
        }
    }

    private function withUgdLock(callable $fn): void
    {
        Cache::lock("ugd:{$this->rjNo}", 10)->block(5, function () use ($fn) {
            DB::transaction(function () use ($fn) {
                $this->lockUGDRow($this->rjNo);
                $fn();
            }, 5);
        });
    }
};
?>

{{-- Tampil di kartu Penilaian (tab Diagnosa Keperawatan): riwayat + implementasi. Formulir perencanaannya
     di modal penuh, dibuka dari tombol kartu Penilaian. --}}
<div>
    <div class="space-y-4">
        {{-- ============================================================
        | RIWAYAT ASUHAN KEPERAWATAN
        ============================================================= --}}
        @forelse (array_reverse($daftarAskep, true) as $idx => $askep)
            <div wire:key="askep-{{ $idx }}-{{ $this->renderKey('modal-asuhan-keperawatan-ugd') }}"
                class="grid grid-cols-1 lg:grid-cols-2 gap-2">

                {{-- Kolom Kiri: Data Diagnosis (riwayat-asuhan-keperawatan.blade.php) --}}
                <div>
                    @include('pages::transaksi.ugd.emr-ugd.asuhan-keperawatan.riwayat-asuhan-keperawatan', [
                        'askep' => $askep,
                        'idx' => $idx,
                        'isFormLocked' => $isFormLocked,
                    ])
                </div>

                {{-- Kolom Kanan: Implementasi & Evaluasi (implementasi-asuhan-keperawatan.blade.php) --}}
                <div>
                    @include(
                        'pages::transaksi.ugd.emr-ugd.asuhan-keperawatan.implementasi-asuhan-keperawatan',
                        [
                            'askep' => $askep,
                            'idx' => $idx,
                            'isFormLocked' => $isFormLocked,
                            'activeImplIndex' => $activeImplIndex,
                            'formImpl' => $formImpl,
                            'errors' => $errors,
                        ]
                    )
                </div>

            </div>
        @empty
            <x-border-form title="Riwayat Asuhan Keperawatan" align="start" bgcolor="bg-surface-soft">
                <x-pesan-kosong :rapat="true" pesan="Belum ada Asuhan Keperawatan." />
            </x-border-form>
        @endforelse
    </div>

    <x-modal :name="$this->namaModal()" size="full" height="full">
        @if ($modalTerbuka)
            <x-tabbed-dirty-modal-content :name="$this->namaModal()" :wireKey="$this->namaModal() . '-isi'" wrapperClass="flex flex-col min-h-full"
                :tabs="[['key' => 'formulir', 'label' => 'Diagnosa Keperawatan', 'saveEvent' => 'save-rm-asuhan-keperawatan-ugd']]">

                {{-- Server memberi tahu formulir sudah tersimpan / dikosongkan → penanda "belum disimpan" dicabut --}}
                <div class="hidden" x-on:asuhan-keperawatan-ugd-bersih.window="markClean('formulir')"></div>

                <x-modul-dokumen.header judul="Diagnosa Keperawatan" ikon="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"
                    jalur="UGD" :jumlah="count($daftarAskep)" :readOnly="$isFormLocked" tutupAlpine="tryClose()">
                    Pilih satu diagnosis, centang yang sesuai, lalu Simpan.
                </x-modul-dokumen.header>

                <div class="px-4 pt-2">
                    <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo" wire:key="asuhan-keperawatan-display-pasien-{{ $rjNo }}" />
                </div>

                <div class="flex-1 p-4 space-y-4" wire:key="{{ $this->renderKey('modal-asuhan-keperawatan-ugd', [$rjNo ?? 'new']) }}"
                    x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
    {{-- ============================================================
    | PANDUAN PENGISIAN
    ============================================================= --}}
    <div class="p-3 border rounded-2xl border-blue-200 bg-blue-50 dark:bg-blue-900/20 dark:border-blue-700"
        x-data="{ showGuide: false }">
        <button type="button" @click="showGuide = !showGuide"
            class="flex items-center justify-between w-full text-left">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-blue-600 dark:text-blue-400" fill="none" stroke="currentColor"
                    viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <span class="text-sm font-semibold text-blue-900 dark:text-blue-200">Panduan Pengisian Asuhan
                    Keperawatan</span>
            </div>
            <svg class="w-4 h-4 transition-transform text-blue-600 dark:text-blue-400"
                :class="showGuide ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
            </svg>
        </button>

        <div x-show="showGuide" x-transition class="mt-3 text-sm text-blue-900 dark:text-blue-200 space-y-3">
            <div>
                <p class="font-bold mb-1">Langkah-langkah:</p>
                <ol class="ml-4 space-y-1.5 list-decimal">
                    <li>Klik <strong>"Sekarang"</strong> untuk mengisi tanggal asuhan keperawatan.</li>
                    <li><strong>Cari diagnosis</strong> di kolom "Pilih Diagnosis Keperawatan" — ketik kode (D.0001)
                        atau nama diagnosis. Data akan muncul dari master SDKI.</li>
                    <li>Setelah diagnosis terpilih, akan muncul <strong>3 kolom</strong>:
                        <ul class="ml-4 mt-1 space-y-1 list-disc">
                            <li><span class="font-bold text-red-700 dark:text-red-400">SDKI (Diagnosis)</span> — Centang
                                penyebab, faktor risiko, dan tanda/gejala yang sesuai kondisi pasien. Rumusan diagnosis
                                akan terbentuk otomatis di bawah.</li>
                            <li><span class="font-bold text-green-700 dark:text-green-400">SLKI (Luaran)</span> —
                                Centang kriteria hasil yang akan dipantau untuk menilai keberhasilan intervensi.</li>
                            <li><span class="font-bold text-blue-700 dark:text-blue-400">SIKI (Intervensi)</span> —
                                Centang tindakan yang direncanakan: Observasi, Terapeutik, Edukasi, dan/atau Kolaborasi.
                            </li>
                        </ul>
                    </li>
                    <li>Klik <strong>"Simpan Asuhan Keperawatan"</strong>. Satu pasien bisa memiliki lebih dari satu
                        diagnosis (sesuai prioritas masalah).</li>
                </ol>
            </div>

            <div class="p-2.5 rounded-lg bg-blue-100 dark:bg-blue-900/30 space-y-1">
                <p class="font-bold">Setelah disimpan:</p>
                <ul class="ml-4 list-disc space-y-0.5">
                    <li>Data muncul di daftar <strong>"Riwayat Asuhan Keperawatan"</strong> di bawah form.</li>
                    <li>Lewat tombol <strong>Implementasi</strong> pada tiap diagnosis, perawat mencentang
                        <strong>tindakan SIKI</strong> yang sudah dilakukan dan memberi
                        <strong>skor evaluasi SLKI (1-5)</strong> untuk menilai capaian luaran.</li>
                </ul>
            </div>

            <p class="text-sm text-blue-600 dark:text-blue-400">Referensi: SDKI, SLKI, SIKI — Persatuan Perawat Nasional
                Indonesia (PPNI)</p>
        </div>
    </div>

        <x-border-form title="Perencanaan Asuhan Keperawatan" align="start" bgcolor="bg-surface-soft">
            <div class="mt-3 space-y-4">

                {{-- Row: Tanggal + LOV --}}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    {{-- Tanggal --}}
                    <div class="flex items-end gap-2">
                        <div class="flex-1">
                            <x-input-label value="Tanggal *" />
                            <x-text-input wire:model="formEntryAsuhanKeperawatan.tglAsuhanKeperawatan"
                                class="w-full mt-1 font-mono text-sm" placeholder="dd/mm/yyyy hh:mm:ss"
                                :error="$errors->has('formEntryAsuhanKeperawatan.tglAsuhanKeperawatan')" />
                            <x-input-error :messages="$errors->get('formEntryAsuhanKeperawatan.tglAsuhanKeperawatan')" class="mt-1" />
                        </div>
                        <x-now-button wire:click="setTglAsuhanKeperawatan" />
                    </div>
                    {{-- LOV --}}
                    <div>
                        <livewire:lov.asuhan-keperawatan.lov-asuhan-keperawatan label="Pilih Diagnosis Keperawatan *"
                            target="ugdFormAsuhanKeperawatan" :disabled="$isFormLocked"
                            wire:key="lov-asuhan-keperawatan-{{ $this->renderKey('modal-asuhan-keperawatan-ugd') }}" />
                        <x-input-error :messages="$errors->get('formEntryAsuhanKeperawatan.diagKepId')" class="mt-1" />
                    </div>
                </div>

                {{-- ============================================================
            | 3-COLUMN LAYOUT: SDKI | SLKI | SIKI (mirip Desnet)
            ============================================================= --}}
                @if (!empty($formEntryAsuhanKeperawatan['diagKepJson']['sdki']))
                    @php
                        $sdki = $formEntryAsuhanKeperawatan['diagKepJson']['sdki'];
                        $slkiList = $formEntryAsuhanKeperawatan['diagKepJson']['slki'] ?? [];
                        $sikiList = $formEntryAsuhanKeperawatan['diagKepJson']['siki'] ?? [];
                        $perumusan = $formEntryAsuhanKeperawatan['perumusanDiagnosis'];
                        $luaranDipilih = $formEntryAsuhanKeperawatan['perencanaanLuaran']['kriteriaHasilDipilih'] ?? [];
                        $tindakanDipilih =
                            $formEntryAsuhanKeperawatan['perencanaanIntervensi']['tindakanDipilih'] ?? [];
                        $isRisiko = !empty($sdki['faktor_risiko']);
                        $hasPenyebab = !empty($sdki['penyebab']);
                    @endphp

                    <div
                        class="grid grid-cols-1 lg:grid-cols-3 gap-0 border border-gray-300 dark:border-gray-600 rounded-lg overflow-hidden text-sm">

                        {{-- ══════════════════════════════════════
                        | KOLOM 1: DIAGNOSIS KEPERAWATAN (SDKI)
                        ══════════════════════════════════════ --}}
                        <div class="border-b lg:border-b-0 lg:border-r border-gray-300 dark:border-gray-600">
                            {{-- Header --}}
                            <div class="px-3 py-2 bg-red-600 text-white font-bold text-center uppercase tracking-wide">
                                Diagnosis Keperawatan
                            </div>

                            <div class="p-3 space-y-3 max-h-[32rem] overflow-y-auto">
                                {{-- Kode & Nama --}}
                                <div>
                                    <p class="font-bold text-ink dark:text-gray-100">
                                        {{ $formEntryAsuhanKeperawatan['diagKepId'] }} —
                                        {{ $formEntryAsuhanKeperawatan['diagKepDesc'] }}
                                    </p>
                                    <p class="text-sm mt-0.5">
                                        <span
                                            class="inline-block px-1.5 py-0.5 rounded bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400 font-medium">{{ $sdki['kategori'] ?? '-' }}</span>
                                        <span
                                            class="inline-block px-1.5 py-0.5 rounded bg-surface-soft text-muted dark:bg-gray-700 dark:text-gray-400 font-medium ml-1">{{ $sdki['subkategori'] ?? '-' }}</span>
                                    </p>
                                </div>

                                {{-- Definisi --}}
                                @if (!empty($sdki['definisi']))
                                    <div>
                                        <p class="font-bold text-muted dark:text-gray-400 mb-0.5">Definisi</p>
                                        <p class="text-body dark:text-gray-300 leading-relaxed">
                                            {{ $sdki['definisi'] }}</p>
                                    </div>
                                @endif

                                {{-- Penyebab (Aktual) --}}
                                @if ($hasPenyebab && !$isRisiko)
                                    <div>
                                        <p class="font-bold text-muted dark:text-gray-400 mb-1">Penyebab</p>
                                        @foreach ($sdki['penyebab'] as $jenis => $items)
                                            @if (is_array($items) && count($items))
                                                <p class="font-semibold text-muted italic mt-1 mb-0.5">
                                                    {{ ucfirst($jenis) }}:</p>
                                                @foreach ($items as $i => $item)
                                                    @php $isOn = in_array($item, $perumusan['penyebabDipilih'] ?? []); @endphp
                                                    <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-red-50 dark:hover:bg-red-900/10 rounded px-1 -mx-1"
                                                        wire:click="togglePerumusan('penyebabDipilih', '{{ addslashes($item) }}')">
                                                        <div
                                                            class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-red-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                            <div
                                                                class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                            </div>
                                                        </div>
                                                        <span
                                                            class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                            {{ $item }}</span>
                                                    </div>
                                                @endforeach
                                            @endif
                                        @endforeach
                                    </div>
                                @endif

                                {{-- Faktor Risiko --}}
                                @if ($isRisiko)
                                    <div>
                                        <p class="font-bold text-muted dark:text-gray-400 mb-1">Faktor Risiko</p>
                                        {{-- faktor_risiko bisa daftar datar atau berkelompok (mis. D.0136: Eksternal/Internal) --}}
                                        @php
                                            $faktorRisikoGrup = collect($sdki['faktor_risiko'])->contains(fn($v) => is_array($v))
                                                ? $sdki['faktor_risiko']
                                                : ['' => $sdki['faktor_risiko']];
                                        @endphp
                                        @foreach ($faktorRisikoGrup as $jenis => $frItems)
                                            @if ($jenis !== '' && is_array($frItems) && count($frItems))
                                                <p class="font-semibold text-muted italic mt-1 mb-0.5">
                                                    {{ ucfirst($jenis) }}:</p>
                                            @endif
                                        @foreach ((array) $frItems as $i => $fr)
                                            @php $isOn = in_array($fr, $perumusan['faktorResikoDipilih'] ?? []); @endphp
                                            <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-orange-50 dark:hover:bg-orange-900/10 rounded px-1 -mx-1"
                                                wire:click="togglePerumusan('faktorResikoDipilih', '{{ addslashes($fr) }}')">
                                                <div
                                                    class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-orange-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                    <div
                                                        class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                    </div>
                                                </div>
                                                <span
                                                    class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                    {{ $fr }}</span>
                                            </div>
                                        @endforeach
                                        @endforeach
                                    </div>
                                @endif

                                {{-- Gejala Tanda Mayor --}}
                                @if (!empty($sdki['gejala_tanda_mayor']))
                                    <div>
                                        <p class="font-bold text-muted dark:text-gray-400 mb-1">Gejala dan Tanda
                                            Mayor</p>
                                        @foreach (['subjektif' => 'tandaMayorSubjDipilih', 'objektif' => 'tandaMayorObjDipilih'] as $tipe => $field)
                                            @if (!empty($sdki['gejala_tanda_mayor'][$tipe]) && !in_array('Tidak tersedia', $sdki['gejala_tanda_mayor'][$tipe]))
                                                <p class="font-semibold text-muted italic mt-1 mb-0.5">
                                                    {{ ucfirst($tipe) }}:</p>
                                                @foreach ($sdki['gejala_tanda_mayor'][$tipe] as $i => $item)
                                                    @php $isOn = in_array($item, $perumusan[$field] ?? []); @endphp
                                                    <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-brand-green/10 dark:hover:bg-emerald-900/10 rounded px-1 -mx-1"
                                                        wire:click="togglePerumusan('{{ $field }}', '{{ addslashes($item) }}')">
                                                        <div
                                                            class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-emerald-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                            <div
                                                                class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                            </div>
                                                        </div>
                                                        <span
                                                            class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                            {{ $item }}</span>
                                                    </div>
                                                @endforeach
                                            @else
                                                <p class="font-semibold text-muted italic mt-1 mb-0.5">
                                                    {{ ucfirst($tipe) }}:</p>
                                                <p class="text-muted-soft ml-1">(Tidak tersedia)</p>
                                            @endif
                                        @endforeach
                                    </div>
                                @endif

                                {{-- Gejala Tanda Minor --}}
                                @if (!empty($sdki['gejala_tanda_minor']))
                                    @php
                                        $hasMinor = false;
                                        foreach ($sdki['gejala_tanda_minor'] as $items) {
                                            if (
                                                is_array($items) &&
                                                count($items) &&
                                                !in_array('Tidak tersedia', $items)
                                            ) {
                                                $hasMinor = true;
                                                break;
                                            }
                                        }
                                    @endphp
                                    @if ($hasMinor)
                                        <div>
                                            <p class="font-bold text-muted dark:text-gray-400 mb-1">Gejala dan Tanda
                                                Minor</p>
                                            @foreach (['subjektif' => 'tandaMinorSubjDipilih', 'objektif' => 'tandaMinorObjDipilih'] as $tipe => $field)
                                                @if (!empty($sdki['gejala_tanda_minor'][$tipe]) && !in_array('Tidak tersedia', $sdki['gejala_tanda_minor'][$tipe]))
                                                    <p class="font-semibold text-muted italic mt-1 mb-0.5">
                                                        {{ ucfirst($tipe) }}:</p>
                                                    @foreach ($sdki['gejala_tanda_minor'][$tipe] as $i => $item)
                                                        @php $isOn = in_array($item, $perumusan[$field] ?? []); @endphp
                                                        <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-teal-50 dark:hover:bg-teal-900/10 rounded px-1 -mx-1"
                                                            wire:click="togglePerumusan('{{ $field }}', '{{ addslashes($item) }}')">
                                                            <div
                                                                class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-teal-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                                <div
                                                                    class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                                </div>
                                                            </div>
                                                            <span
                                                                class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                                {{ $item }}</span>
                                                        </div>
                                                    @endforeach
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif
                                @endif

                                {{-- Kondisi Klinis Terkait (toggle pilih) --}}
                                @if (!empty($sdki['kondisi_klinis_terkait']) && !in_array('Tidak tersedia', $sdki['kondisi_klinis_terkait']))
                                    <div>
                                        <p class="font-bold text-muted dark:text-gray-400 mb-1">Kondisi Klinis
                                            Terkait</p>
                                        @foreach ($sdki['kondisi_klinis_terkait'] as $i => $item)
                                            @php $isOn = in_array($item, $perumusan['kondisiKlinisDipilih'] ?? []); @endphp
                                            <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-blue-50 dark:hover:bg-blue-900/10 rounded px-1 -mx-1"
                                                wire:click="togglePerumusan('kondisiKlinisDipilih', '{{ addslashes($item) }}')">
                                                <div
                                                    class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-blue-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                    <div
                                                        class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                    </div>
                                                </div>
                                                <span
                                                    class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                    {{ $item }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>

                        {{-- ══════════════════════════════════════
                        | KOLOM 2: LUARAN KEPERAWATAN (SLKI)
                        ══════════════════════════════════════ --}}
                        <div class="border-b lg:border-b-0 lg:border-r border-gray-300 dark:border-gray-600">
                            <div
                                class="px-3 py-2 bg-green-600 text-white font-bold text-center uppercase tracking-wide">
                                Luaran Keperawatan
                            </div>

                            <div class="p-3 space-y-3 max-h-[32rem] overflow-y-auto">
                                @forelse ($slkiList as $luaran)
                                    <div>
                                        <p class="font-bold text-ink dark:text-gray-100 mb-1">
                                            {{ $luaran['kode'] ?? '' }} — {{ $luaran['nama'] ?? '' }}
                                        </p>
                                        @if (!empty($luaran['kriteria_hasil']))
                                            <p class="font-semibold text-muted mb-1">Kriteria Hasil:</p>
                                            @foreach ($luaran['kriteria_hasil'] as $i => $kh)
                                                @php $isOn = in_array($kh, $luaranDipilih); @endphp
                                                <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-green-50 dark:hover:bg-green-900/10 rounded px-1 -mx-1"
                                                    wire:click="toggleKriteriaHasil('{{ addslashes($kh) }}')">
                                                    <div
                                                        class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-green-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                        <div
                                                            class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                        </div>
                                                    </div>
                                                    <span
                                                        class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                        {{ $kh }}</span>
                                                </div>
                                            @endforeach
                                        @endif
                                    </div>
                                    @if (!$loop->last)
                                        <hr class="border-hairline dark:border-gray-700">
                                    @endif
                                @empty
                                    <x-pesan-kosong :rapat="true" pesan="Tidak ada data luaran." />
                                @endforelse
                            </div>
                        </div>

                        {{-- ══════════════════════════════════════
                        | KOLOM 3: INTERVENSI KEPERAWATAN (SIKI)
                        ══════════════════════════════════════ --}}
                        <div>
                            <div
                                class="px-3 py-2 bg-blue-600 text-white font-bold text-center uppercase tracking-wide">
                                Intervensi Keperawatan
                            </div>

                            <div class="p-3 space-y-3 max-h-[32rem] overflow-y-auto">
                                @forelse ($sikiList as $intervensi)
                                    <div>
                                        <p class="font-bold text-ink dark:text-gray-100">
                                            {{ $intervensi['kode'] ?? '' }} — {{ $intervensi['nama'] ?? '' }}
                                        </p>
                                        @if (!empty($intervensi['definisi']))
                                            <p class="text-muted dark:text-gray-400 italic mt-0.5 mb-1">
                                                {{ $intervensi['definisi'] }}</p>
                                        @endif

                                        @if (!empty($intervensi['tindakan']))
                                            @foreach ($intervensi['tindakan'] as $kategori => $tindakanList)
                                                @if (is_array($tindakanList) && count($tindakanList))
                                                    <p class="font-semibold text-muted mt-1.5 mb-0.5">
                                                        {{ ucfirst($kategori) }}:</p>
                                                    @foreach ($tindakanList as $i => $t)
                                                        @php $isOn = in_array($t, $tindakanDipilih); @endphp
                                                        <div class="flex items-start gap-2 py-0.5 cursor-pointer hover:bg-blue-50 dark:hover:bg-blue-900/10 rounded px-1 -mx-1"
                                                            wire:click="toggleTindakan('{{ addslashes($t) }}')">
                                                            <div
                                                                class="shrink-0 w-8 h-[18px] mt-0.5 rounded-full transition-colors {{ $isOn ? 'bg-blue-500' : 'bg-gray-300 dark:bg-gray-600' }}">
                                                                <div
                                                                    class="w-3.5 h-3.5 mt-[1px] bg-canvas rounded-full shadow transition-transform {{ $isOn ? 'translate-x-[17px]' : 'translate-x-[1px]' }}">
                                                                </div>
                                                            </div>
                                                            <span
                                                                class="{{ $isOn ? 'text-ink dark:text-gray-100 font-medium' : 'text-muted dark:text-gray-400' }}">{{ $i + 1 }}.
                                                                {{ $t }}</span>
                                                        </div>
                                                    @endforeach
                                                @endif
                                            @endforeach
                                        @endif
                                    </div>
                                    @if (!$loop->last)
                                        <hr class="border-hairline dark:border-gray-700 my-2">
                                    @endif
                                @empty
                                    <x-pesan-kosong :rapat="true" pesan="Tidak ada data intervensi." />
                                @endforelse
                            </div>
                        </div>

                    </div>

                    {{-- Rumusan Diagnosis --}}
                    @if (
                        !empty($perumusan['rumusanDiagnosis']) &&
                            $perumusan['rumusanDiagnosis'] !== $formEntryAsuhanKeperawatan['diagKepDesc']
                    )
                        <div
                            class="rounded-lg border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-900/30 px-4 py-3">
                            <p
                                class="text-sm font-bold text-indigo-700 dark:text-indigo-400 uppercase tracking-wide mb-1">
                                Rumusan Diagnosis Keperawatan</p>
                            <p class="text-sm text-indigo-900 dark:text-indigo-200 font-medium leading-relaxed">
                                {{ $perumusan['rumusanDiagnosis'] }}</p>
                        </div>
                    @endif
                    <x-input-error :messages="$errors->get('formEntryAsuhanKeperawatan.perumusanDiagnosis.rumusanDiagnosis')" class="mt-1" />

                @endif

            </div>
        </x-border-form>
                </div>

                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <p class="mr-auto text-sm text-muted dark:text-gray-400">Simpan menyimpan diagnosa ini dan menutup.</p>
                        <x-secondary-button type="button" x-on:click="tryClose()"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                        <x-primary-button type="button" wire:click="addAsuhanKeperawatan" wire:target="addAsuhanKeperawatan"
                            wire:loading.attr="disabled" class="gap-1.5 min-w-[150px] justify-center"><x-ikon nama="simpan" ukuran="w-5 h-5" /> Simpan</x-primary-button>
                    </div>
                </div>
            </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>

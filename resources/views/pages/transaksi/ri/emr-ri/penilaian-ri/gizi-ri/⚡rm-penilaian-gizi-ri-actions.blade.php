<?php
// resources/views/pages/transaksi/ri/emr-ri/penilaian/gizi-ri/rm-penilaian-gizi-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Options\GiziOptions;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Livewire\Attributes\On;

new class extends Component {
    use EmrRITrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    /** IRISAN dokumen: hanya daftar `penilaian.gizi`. */
    public array $daftarGizi = [];

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-penilaian-gizi-ri'];

    public array $formEntryGizi = [
        'tglPenilaian' => '',
        'petugasPenilai' => '',
        'petugasPenilaiCode' => '',
        'gizi' => [
            'beratBadan' => '',
            'tinggiBadan' => '',
            'imt' => '',
            'kebutuhanGizi' => '',
            'skorSkrining' => 0,
            'kategoriGizi' => '',
            'skriningGizi' => [],
            'programDiet' => '',
            'programDietKet' => '',
            'catatan' => '',
        ],
    ];

    // Port list GIZIM_DIET dari Oracle Forms rit003gizi.fmb (ANTRI_RI_GIZI → RSTXN_RIGIZIS),
    // urutan & redaksi persis list item legacy. Sumber tunggal: App\Support\Options\GiziOptions
    // (dipakai juga worklist Gizi Rawat Inap /ri/gizi).
    public array $programDietOptions = GiziOptions::PROGRAM_DIET;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->daftarGizi = $data['penilaian']['gizi'] ?? [];
    }

    public array $skriningGiziAwalOptions = [
        'perubahanBeratBadan' => [['perubahan' => 'Tidak ada perubahan', 'score' => 0], ['perubahan' => 'Turun 5-10%', 'score' => 1], ['perubahan' => 'Turun >10%', 'score' => 2]],
        'asupanMakanan' => [['asupan' => 'Cukup', 'score' => 0], ['asupan' => 'Kurang', 'score' => 1], ['asupan' => 'Sangat kurang', 'score' => 2]],
        'penyakit' => [['penyakit' => 'Tidak ada', 'score' => 0], ['penyakit' => 'Ringan', 'score' => 1], ['penyakit' => 'Berat', 'score' => 2]],
    ];

    /**
     * riHdrNo boleh datang lewat PROP (worklist Gizi & tab Penilaian EMR RI) maupun
     * event open-rm-penilaian-gizi-ri. Dulu worklist Gizi hanya mengandalkan event,
     * sementara pembungkusnya berganti wire:key saat pasien dibuka sehingga komponen
     * ini di-mount ulang pada respons yang sama — bila event tiba sebelum instance
     * baru siap, riHdrNo kosong dan Simpan gagal "Data RI # tidak ditemukan untuk
     * di-lock". Memuat dari prop membuatnya tidak bergantung urutan event.
     */
    public function mount(?string $riHdrNo = null): void
    {
        $this->registerAreas(['modal-penilaian-gizi-ri']);

        if (filled($riHdrNo)) {
            $this->open($riHdrNo);
        }
    }

    /** Guard sebelum menulis: tanpa nomor RI, lockRIRow melempar pesan yang membingungkan. */
    private function pasienSiap(): bool
    {
        if (empty($this->riHdrNo)) {
            $this->dispatch('toast', type: 'error', message: 'Data pasien belum termuat. Tutup lalu buka ulang pasien ini.');
            return false;
        }

        return true;
    }

    #[On('open-rm-penilaian-gizi-ri')]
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

        $this->isFormLocked = $this->checkEmrRIStatus($riHdrNo);

        $this->incrementVersion('modal-penilaian-gizi-ri');
    }

    public function setTglPenilaianGizi(): void
    {
        $this->formEntryGizi['tglPenilaian'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    public function updatedFormEntryGiziGiziBeratBadan(): void
    {
        $this->hitungImt();
    }
    public function updatedFormEntryGiziGiziTinggiBadan(): void
    {
        $this->hitungImt();
    }

    private function hitungImt(): void
    {
        $bb = (float) ($this->formEntryGizi['gizi']['beratBadan'] ?? 0);
        $tb = (float) ($this->formEntryGizi['gizi']['tinggiBadan'] ?? 0);
        if ($bb > 0 && $tb > 0) {
            $this->formEntryGizi['gizi']['imt'] = round($bb / pow($tb / 100, 2), 2);
        }
    }

    public function updatedFormEntryGiziGiziSkriningGizi(): void
    {
        $this->hitungSkorGizi();
    }

    private function hitungSkorGizi(): void
    {
        $selected = $this->formEntryGizi['gizi']['skriningGizi'] ?? [];
        $fieldKeys = ['perubahanBeratBadan' => 'perubahan', 'asupanMakanan' => 'asupan', 'penyakit' => 'penyakit'];
        $skor = 0;
        foreach ($this->skriningGiziAwalOptions as $key => $opts) {
            if (!isset($selected[$key])) {
                continue;
            }
            $fk = $fieldKeys[$key] ?? $key;
            foreach ($opts as $opt) {
                if (($opt[$fk] ?? null) === $selected[$key]) {
                    $skor += (int) $opt['score'];
                    break;
                }
            }
        }
        $this->formEntryGizi['gizi']['skorSkrining'] = $skor;
        $this->formEntryGizi['gizi']['kategoriGizi'] = $skor >= 2 ? 'Berisiko Malnutrisi' : 'Normal';
    }

    protected function rules(): array
    {
        return [
            'formEntryGizi.tglPenilaian' => 'required|date_format:d/m/Y H:i:s',
            'formEntryGizi.gizi.beratBadan' => 'required|numeric|min:1',
            'formEntryGizi.gizi.tinggiBadan' => 'required|numeric|min:1',
        ];
    }

    protected function messages(): array
    {
        return [
            'formEntryGizi.tglPenilaian.required' => ':attribute wajib diisi.',
            'formEntryGizi.tglPenilaian.date_format' => ':attribute harus format dd/mm/yyyy hh:mm:ss.',
            'formEntryGizi.gizi.beratBadan.required' => ':attribute wajib diisi.',
            'formEntryGizi.gizi.beratBadan.numeric' => ':attribute harus berupa angka.',
            'formEntryGizi.gizi.beratBadan.min' => ':attribute minimal :min.',
            'formEntryGizi.gizi.tinggiBadan.required' => ':attribute wajib diisi.',
            'formEntryGizi.gizi.tinggiBadan.numeric' => ':attribute harus berupa angka.',
            'formEntryGizi.gizi.tinggiBadan.min' => ':attribute minimal :min.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formEntryGizi.tglPenilaian' => 'Tanggal Penilaian',
            'formEntryGizi.gizi.beratBadan' => 'Berat Badan',
            'formEntryGizi.gizi.tinggiBadan' => 'Tinggi Badan',
        ];
    }

    #[On('save-rm-penilaian-gizi-ri')]
    public function addAssessmentGizi(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang.');
            return;
        }
        if (!$this->pasienSiap()) {
            return;
        }

        $this->formEntryGizi['petugasPenilai'] = auth()->user()->myuser_name;
        $this->formEntryGizi['petugasPenilaiCode'] = auth()->user()->myuser_code;

        // Auto-isi tanggal kalau kosong (Gizi: tgl selalu wajib, stempel saat Simpan = realtime).
        if (empty($this->formEntryGizi['tglPenilaian'])) {
            $this->setTglPenilaianGizi();
        }

        $this->validateWithToast();

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $fresh['penilaian']['gizi'][] = $this->formEntryGizi;
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Tambah Penilaian Gizi — ' . ($this->formEntryGizi['tglPenilaian'] ?? '-'), 'MR');
                $this->muatDariDokumen($fresh);
            });
            $this->reset(['formEntryGizi']);
            $this->afterSave('Penilaian Gizi berhasil disimpan.');
            $this->jadwalkanPenilaianSatuSehat();
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    public function removeAssessmentGizi(int $index): void
    {
        if ($this->isFormLocked || !$this->pasienSiap()) {
            return;
        }

        try {
            DB::transaction(function () use ($index) {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?? [];
                $tglHapus = $fresh['penilaian']['gizi'][$index]['tglPenilaian'] ?? '-';
                array_splice($fresh['penilaian']['gizi'], $index, 1);
                $fresh['penilaian']['gizi'] = array_values($fresh['penilaian']['gizi']);
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Hapus Penilaian Gizi — entri ' . $tglHapus, 'MR');
                $this->muatDariDokumen($fresh);
            });
            $this->afterSave('Gizi dihapus.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /**
     * SATUSEHAT otomatis (saklar SATUSEHAT_QUEUE_REDIS): entri penilaian baru (risiko jatuh / gizi) → langkah Penilaian RI. Jeda 120 dtk: perubahan beruntun
     * terkumpul jadi satu kiriman (langkah hanya mengirim yang belum terkirim / berubah). Hanya bila Encounter RI
     * sudah terkirim — sebelum itu ikut sapuan pemicu Kasir Pulang RI (jadwalkanPemicuRi 'pasien-pulang').
     */
    private function jadwalkanPenilaianSatuSehat(): void
    {
        $encounterSatuSehatRiAda = !empty($this->findDataRI($this->riHdrNo)['satusehat']['encounterId'] ?? null);
        if ($encounterSatuSehatRiAda && !AntreanSatuSehat::jadwalkanKirimRi((string) $this->riHdrNo, 'penilaian', 120)) {
            $this->dispatch('toast', type: 'warning', message: 'Kirim otomatis SATUSEHAT tidak masuk antrean (Redis tidak terjangkau). Kirim lewat tombol SATUSEHAT di modal.', title: 'SATUSEHAT');
        }
    }

    private function afterSave(string $msg): void
    {
        $this->incrementVersion('modal-penilaian-gizi-ri');
        $this->dispatch('penilaian-ri-saved', riHdrNo: $this->riHdrNo);
        $this->dispatch('refresh-after-ri.saved', tab: 'penilaian', subTab: 'gizi');
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->reset(['formEntryGizi']);
    }
};
?>

<div wire:key="{{ $this->renderKey('modal-penilaian-gizi-ri', [$riHdrNo ?? 'new']) }}" class="space-y-4">

    @if (!$isFormLocked)
        <x-border-form title="Form Penilaian Gizi" align="start" bgcolor="bg-surface-soft">
            <div class="mt-4 space-y-4">

                {{-- Antropometri & Skrining — dua frame sebelahan --}}
                <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">

                    {{-- Frame: tanggal + antropometri + kebutuhan gizi --}}
                    <x-border-form title="Antropometri & Kebutuhan Gizi" align="start" bgcolor="bg-canvas">
                        <div class="mt-3 space-y-4">
                            <div>
                                <x-input-label value="Tanggal Penilaian *" />
                                <div class="flex gap-2 mt-1 sm:max-w-md">
                                    <x-text-input wire:model="formEntryGizi.tglPenilaian" placeholder="dd/mm/yyyy hh:ii:ss"
                                        :error="$errors->has('formEntryGizi.tglPenilaian')" class="w-full" />
                                    <x-now-button wire:click="setTglPenilaianGizi" />
                                </div>
                            </div>

                            {{-- Berat Badan / Tinggi Badan / IMT / Kebutuhan Gizi — 1 baris --}}
                            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                                <div>
                                    <x-input-label value="Berat Badan (kg) *" />
                                    <x-text-input type="number" step="0.1" wire:model.live="formEntryGizi.gizi.beratBadan"
                                        :error="$errors->has('formEntryGizi.gizi.beratBadan')" class="w-full mt-1" />
                                    <x-input-error :messages="$errors->get('formEntryGizi.gizi.beratBadan')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Tinggi Badan (cm) *" />
                                    <x-text-input type="number" step="0.1" wire:model.live="formEntryGizi.gizi.tinggiBadan"
                                        :error="$errors->has('formEntryGizi.gizi.tinggiBadan')" class="w-full mt-1" />
                                    <x-input-error :messages="$errors->get('formEntryGizi.gizi.tinggiBadan')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="IMT (auto)" />
                                    <x-text-input wire:model="formEntryGizi.gizi.imt" readonly
                                        class="w-full mt-1 bg-surface-soft cursor-not-allowed" />
                                </div>
                                <div>
                                    <x-input-label value="Kebutuhan Gizi" />
                                    <x-text-input wire:model="formEntryGizi.gizi.kebutuhanGizi" placeholder="1800 kkal/hari"
                                        class="w-full mt-1" />
                                </div>
                            </div>
                        </div>
                    </x-border-form>

                    <x-border-form title="Skrining Gizi" align="start" bgcolor="bg-canvas">
                        <div class="mt-3 space-y-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="px-2 py-0.5 text-xs font-bold text-white rounded-full bg-brand">
                                    Skor: {{ $formEntryGizi['gizi']['skorSkrining'] ?? 0 }}
                                </span>
                                @if ($formEntryGizi['gizi']['kategoriGizi'] ?? '')
                                    <span
                                        class="px-2 py-0.5 text-xs font-bold rounded-full
                                        {{ ($formEntryGizi['gizi']['kategoriGizi'] ?? '') == 'Berisiko Malnutrisi' ? 'bg-orange-100 text-orange-700' : 'bg-green-100 text-green-700' }}">
                                        {{ $formEntryGizi['gizi']['kategoriGizi'] }}
                                    </span>
                                @endif
                                <span class="text-xs text-muted-soft">Skor ≥2 = Berisiko Malnutrisi</span>
                            </div>
                            @php $fieldKeys = ['perubahanBeratBadan' => 'perubahan', 'asupanMakanan' => 'asupan', 'penyakit' => 'penyakit']; @endphp
                            {{-- 3 dropdown skrining — 1 baris --}}
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            @foreach ($skriningGiziAwalOptions as $key => $options)
                                @php
                                    $fk = $fieldKeys[$key] ?? $key;
                                    $lb = match ($key) {
                                        'perubahanBeratBadan' => 'Perubahan Berat Badan',
                                        'asupanMakanan' => 'Asupan Makanan',
                                        'penyakit' => 'Kondisi Penyakit',
                                        default => ucwords($key),
                                    };
                                @endphp
                                <div>
                                    <x-input-label :value="$lb" />
                                    <x-select-input wire:model.live="formEntryGizi.gizi.skriningGizi.{{ $key }}"
                                        class="w-full mt-1">
                                        <option value="">-- Pilih --</option>
                                        @foreach ($options as $opt)
                                            <option value="{{ $opt[$fk] }}">
                                                {{ $opt[$fk] }} (Skor: {{ $opt['score'] }})
                                            </option>
                                        @endforeach
                                    </x-select-input>
                                </div>
                            @endforeach
                            </div>
                        </div>
                    </x-border-form>

                </div>

                {{-- Frame: program diet (port "Jenis Diet" rit003gizi.fmb) + catatan — sebaris --}}
                <x-border-form title="Program Diet & Catatan" align="start" bgcolor="bg-canvas">
                    <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <x-input-label value="Program Diet" />
                            <x-select-input wire:model="formEntryGizi.gizi.programDiet" class="w-full mt-1">
                                <option value="">-- Pilih Jenis Diet --</option>
                                @foreach ($programDietOptions as $diet)
                                    <option value="{{ $diet }}">{{ $diet }}</option>
                                @endforeach
                            </x-select-input>
                        </div>
                        <div>
                            <x-input-label value="Keterangan Diet" />
                            <x-text-input wire:model="formEntryGizi.gizi.programDietKet"
                                placeholder="mis. bertahap, sesuai toleransi" class="w-full mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Catatan" />
                            <x-text-input wire:model="formEntryGizi.gizi.catatan" class="w-full mt-1" />
                        </div>
                    </div>
                </x-border-form>

            </div>
        </x-border-form>
    @endif

    @if (collect($daftarGizi)->filter(fn($r) => filled(data_get($r, 'tglPenilaian')))->isNotEmpty())
        <x-border-form title="Riwayat Penilaian Gizi" align="start" bgcolor="bg-canvas">
            <div class="mt-3 overflow-x-auto rounded-2xl border border-hairline dark:border-gray-700">
                <table class="min-w-full text-sm">
                    <thead class="bg-surface-card dark:bg-gray-800">
                        <tr class="text-xs font-semibold tracking-wide text-left uppercase text-muted dark:text-gray-300">
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Tgl Penilaian / Petugas</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">BB / TB / IMT</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Skrining</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Program Diet</th>
                            <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700">Catatan</th>
                            @if (!$isFormLocked)
                                <th class="px-4 py-3 whitespace-nowrap border-b border-hairline dark:border-gray-700"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_reverse(array_filter($daftarGizi, fn($r) => filled(data_get($r, 'tglPenilaian'))), true) as $i => $row)
                            @php
                                $kat = $row['gizi']['kategoriGizi'] ?? '-';
                                $rowBg =
                                    $kat === 'Berisiko Malnutrisi'
                                        ? 'bg-orange-50 hover:bg-orange-100'
                                        : ($kat === 'Normal'
                                            ? 'bg-green-50 hover:bg-green-100'
                                            : 'hover:bg-surface-soft');
                            @endphp
                            <tr class="border-b border-hairline dark:border-gray-700 {{ $rowBg }}">
                                <td class="px-4 py-3 whitespace-nowrap">
                                    {{ $row['tglPenilaian'] ?? '-' }}
                                    <span class="block text-xs text-muted-soft">{{ $row['petugasPenilai'] ?? '-' }}</span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    {{ $row['gizi']['beratBadan'] ?? '' ?: '-' }} kg
                                    · {{ $row['gizi']['tinggiBadan'] ?? '' ?: '-' }} cm
                                    · IMT <span class="font-bold">{{ $row['gizi']['imt'] ?? '' ?: '-' }}</span>
                                </td>
                                <td class="px-4 py-3">
                                    @if (filled($kat) && $kat !== '-')
                                        <span
                                            class="px-2 py-0.5 rounded-full text-sm font-medium whitespace-nowrap
                                            {{ $kat === 'Berisiko Malnutrisi' ? 'bg-orange-100 text-orange-700' : 'bg-green-100 text-green-700' }}">
                                            {{ $kat }} (skor {{ $row['gizi']['skorSkrining'] ?? '-' }})
                                        </span>
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    {{ $row['gizi']['programDiet'] ?? '' ?: '-' }}
                                    @if (filled($row['gizi']['programDietKet'] ?? ''))
                                        <span class="block text-xs text-muted-soft">{{ $row['gizi']['programDietKet'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-muted max-w-xs truncate">
                                    {{ $row['gizi']['catatan'] ?? '' ?: '-' }}</td>
                                @if (!$isFormLocked)
                                    <td class="px-4 py-3">
                                        <x-hapus-button wire:click="removeAssessmentGizi({{ $i }})" confirm="Hapus data gizi ini?" />
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-border-form>
    @else
        <p class="text-sm text-center text-muted-soft py-6">Belum ada data penilaian gizi.</p>
    @endif
</div>
